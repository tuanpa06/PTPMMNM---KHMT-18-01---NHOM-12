import json
from pathlib import Path
import joblib
import pandas as pd
from flask import Flask, jsonify, request


BASE_DIR = Path(__file__).resolve().parent
MODEL_PATH = BASE_DIR / "model" / "delay_model.joblib"
METRICS_PATH = BASE_DIR / "model" / "metrics.json"

VND_PRICE_DIVISOR = 4000.0
VND_FREIGHT_DIVISOR = 1000.0

app = Flask(__name__)
app.json.ensure_ascii = False
artifact = None
metrics_cache = None


def load_artifact():
    global artifact
    if artifact is None:
        if not MODEL_PATH.exists():
            raise FileNotFoundError(
                f"Chua co file mo hinh tai {MODEL_PATH}. Hay chay python train.py truoc."
            )
        artifact = joblib.load(MODEL_PATH)
    return artifact


def load_metrics() -> dict:
    global metrics_cache
    if metrics_cache is None:
        if METRICS_PATH.exists():
            metrics_cache = json.loads(METRICS_PATH.read_text(encoding="utf-8"))
        else:
            metrics_cache = {"test_late_rate": 0.0349}
    return metrics_cache


def classify_level(score: float, high_th: float, med_th: float) -> str:
    if score >= high_th:
        return "high"
    if score >= med_th:
        return "medium"
    return "low"


def make_feature_row(
    hour: float,
    dow: float,
    month: float,
    item_count: float,
    total_price: float,
    total_freight: float,
    promised_days: float,
) -> dict:
    ic = max(float(item_count), 1.0)
    tp = max(float(total_price), 0.0)
    tf = max(float(total_freight), 0.0)
    pd_days = max(float(promised_days), 0.0)

    return {
        "purchase_hour": float(hour),
        "purchase_dayofweek": float(dow),
        "purchase_month": float(month),
        "is_weekend": float(dow >= 5),
        "item_count": ic,
        "total_price": tp,
        "total_freight": tf,
        "promised_days": pd_days,
        "freight_ratio": tf / (tp + 1.0),
        "freight_per_day": tf / (pd_days + 1.0),
        "price_per_item": tp / ic,
        "freight_per_item": tf / ic,
        "is_short_deadline": float(pd_days <= 7),
    }


def fmt_money(val: float, is_vnd: bool) -> str:
    if is_vnd:
        return f"{int(round(val)):,} ₫".replace(",", ".")
    return f"{val:.1f}"


def compute_model_explanation(
    loaded: dict,
    hour: float,
    dow: float,
    month: float,
    item_count: int,
    raw_price: float,
    raw_freight: float,
    ml_price: float,
    ml_freight: float,
    promised_days: int,
    is_vnd: bool,
    high_th: float,
    med_th: float,
) -> tuple[float, str, list[str], list[dict]]:
    cols = loaded["feature_columns"]
    med = loaded["feature_stats"].get(
        "medians",
        {
            "purchase_hour": 14.0,
            "purchase_dayofweek": 2.0,
            "purchase_month": 5.0,
            "item_count": 1.0,
            "total_price": 89.0,
            "total_freight": 17.0,
            "promised_days": 23.0,
        },
    )

    base_row = make_feature_row(
        hour, dow, month, item_count, ml_price, ml_freight, promised_days
    )
    perturb_specs = [
        (
            "freight",
            f"Cước vận chuyển ({fmt_money(raw_freight, is_vnd)})",
            make_feature_row(
                hour, dow, month, item_count, ml_price, med["total_freight"], promised_days
            ),
        ),
        (
            "promised_days",
            f"Hạn giao ({promised_days} ngày)",
            make_feature_row(
                hour, dow, month, item_count, ml_price, ml_freight, med["promised_days"]
            ),
        ),
        (
            "price",
            f"Giá trị hàng ({fmt_money(raw_price, is_vnd)})",
            make_feature_row(
                hour, dow, month, item_count, med["total_price"], ml_freight, promised_days
            ),
        ),
        (
            "item_count",
            f"Số kiện ({item_count} mặt hàng)",
            make_feature_row(
                hour, dow, month, med["item_count"], ml_price, ml_freight, promised_days
            ),
        ),
        (
            "timing",
            f"Thời điểm đặt (tháng {int(month)})",
            make_feature_row(
                med["purchase_hour"],
                med["purchase_dayofweek"],
                med["purchase_month"],
                item_count,
                ml_price,
                ml_freight,
                promised_days,
            ),
        ),
    ]

    batch_rows = [base_row] + [spec[2] for spec in perturb_specs]
    batch_df = pd.DataFrame(batch_rows)[cols]
    probs = loaded["model"].predict_proba(batch_df)[:, 1]

    base_score = float(probs[0])
    risk_level = classify_level(base_score, high_th, med_th)

    impacts = []
    for idx, (key, label, _) in enumerate(perturb_specs, start=1):
        delta = base_score - float(probs[idx])
        impacts.append(
            {
                "factor": key,
                "label": label,
                "delta": round(delta, 4),
                "delta_pct": round(delta * 100.0, 2),
            }
        )

    threshold_eps = 0.0015
    if risk_level in ("high", "medium"):
        primary = sorted(
            [x for x in impacts if x["delta"] > threshold_eps],
            key=lambda x: x["delta"],
            reverse=True,
        )
    else:
        primary = sorted(
            [x for x in impacts if x["delta"] < -threshold_eps],
            key=lambda x: x["delta"],
        )

    selected = primary[:2]
    if len(selected) < 2:
        existing = {x["factor"] for x in selected}
        rest = sorted(
            [
                x
                for x in impacts
                if x["factor"] not in existing and abs(x["delta"]) > threshold_eps
            ],
            key=lambda x: abs(x["delta"]),
            reverse=True,
        )
        selected.extend(rest[: 2 - len(selected)])

    reasons = []
    for item in selected:
        pct = item["delta_pct"]
        if item["delta"] > 0:
            reasons.append(f"{item['label']} làm tăng nguy cơ (+{pct:.1f}%)")
        else:
            reasons.append(f"{item['label']} giúp giảm nguy cơ ({pct:.1f}%)")

    if not reasons:
        reasons.append("Các chỉ số đơn nằm sát mức trung bình của dữ liệu huấn luyện")

    return base_score, risk_level, reasons, impacts


@app.route("/health", methods=["GET"])
def health():
    try:
        loaded = load_artifact()
        return jsonify(
            {
                "status": "ok",
                "model_version": loaded["model_version"],
                "model_name": loaded.get("model_name", "HistGradientBoostingClassifier"),
            }
        ), 200
    except Exception as exc:
        return jsonify({"status": "error", "message": str(exc)}), 503


@app.route("/model-info", methods=["GET"])
def model_info():
    try:
        loaded = load_artifact()
        metrics = load_metrics()
        return jsonify(
            {
                "status": "ok",
                "model_version": loaded["model_version"],
                "model_name": loaded.get("model_name", "HistGradientBoostingClassifier"),
                "feature_columns": loaded["feature_columns"],
                "feature_stats": loaded["feature_stats"],
                "metrics": metrics,
            }
        ), 200
    except Exception as exc:
        return jsonify({"status": "error", "message": str(exc)}), 503


@app.route("/predict", methods=["POST"])
def predict():
    data = request.get_json(silent=True)
    if not isinstance(data, dict):
        return jsonify({"error": "Body phai la JSON hop le"}), 400

    required = [
        "order_code",
        "purchased_at",
        "item_count",
        "total_price",
        "total_freight",
        "promised_days",
    ]
    missing = [field for field in required if field not in data]
    if missing:
        return jsonify({"error": f"Thieu truong bat buoc: {', '.join(missing)}"}), 400

    try:
        purchased_dt = pd.to_datetime(data["purchased_at"])
        if pd.isna(purchased_dt):
            raise ValueError("purchased_at khong dung dinh dang ngay gio")

        item_count = int(data["item_count"])
        total_price = float(data["total_price"])
        total_freight = float(data["total_freight"])
        promised_days = int(data["promised_days"])

        if item_count <= 0 or total_price < 0 or total_freight < 0 or promised_days < 0:
            raise ValueError("Gia tri so khong hop le (am hoac bang 0)")
    except (ValueError, TypeError) as exc:
        return jsonify({"error": str(exc)}), 400

    is_vnd = (total_freight >= 5000.0) or (total_price >= 10000.0)
    ml_price = total_price / VND_PRICE_DIVISOR if is_vnd else total_price
    ml_freight = total_freight / VND_FREIGHT_DIVISOR if is_vnd else total_freight

    loaded = load_artifact()
    stats = loaded["feature_stats"]
    metrics = load_metrics()

    high_th = float(data.get("high_threshold") or stats["risk_high_threshold"])
    med_th = float(data.get("medium_threshold") or stats["risk_medium_threshold"])
    baseline_rate = float(metrics.get("test_late_rate", 0.0349))

    score, risk_level, reasons, impacts = compute_model_explanation(
        loaded=loaded,
        hour=float(purchased_dt.hour),
        dow=float(purchased_dt.day_of_week),
        month=float(purchased_dt.month),
        item_count=item_count,
        raw_price=total_price,
        raw_freight=total_freight,
        ml_price=ml_price,
        ml_freight=ml_freight,
        promised_days=promised_days,
        is_vnd=is_vnd,
        high_th=high_th,
        med_th=med_th,
    )
    rel_risk = round(score / baseline_rate, 2) if baseline_rate > 0 else 1.0

    return jsonify(
        {
            "order_code": str(data["order_code"]),
            "risk_score": round(score, 4),
            "risk_level": risk_level,
            "reasons": reasons,
            "feature_impacts": impacts,
            "relative_risk": rel_risk,
            "baseline_rate": baseline_rate,
            "thresholds_used": {"high": round(high_th, 4), "medium": round(med_th, 4)},
            "model_version": loaded["model_version"],
        }
    ), 200


if __name__ == "__main__":
    load_artifact()
    app.run(host="127.0.0.1", port=8000, debug=False)
