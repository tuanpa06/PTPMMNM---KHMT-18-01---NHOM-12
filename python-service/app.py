import json
from pathlib import Path
import joblib
import pandas as pd
from flask import Flask, jsonify, request


BASE_DIR = Path(__file__).resolve().parent
MODEL_PATH = BASE_DIR / "model" / "delay_model.joblib"
METRICS_PATH = BASE_DIR / "model" / "metrics.json"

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


def explain_reasons(ml_price: float, ml_freight: float, promised: int, items: int, stats: dict, is_vnd: bool) -> list[str]:
    reasons = []
    freight_p75 = float(stats["freight_p75"])
    promised_p25 = int(round(float(stats["promised_days_p25"])))
    price_p75 = float(stats["price_p75"])

    if ml_freight >= freight_p75:
        if is_vnd:
            reasons.append(f"Cước vận chuyển cao ({int(round(ml_freight * 5000)):,} ₫)".replace(",", "."))
        else:
            reasons.append(f"Phí ship cao ({ml_freight:.1f} ≥ mốc {freight_p75:.1f})")
    if promised <= promised_p25:
        reasons.append(f"Hẹn giao ngắn ({promised} ngày ≤ mốc {promised_p25} ngày)")
    if items >= 3:
        reasons.append(f"Đơn nhiều kiện ({items} mặt hàng)")
    if ml_price >= price_p75:
        if is_vnd:
            reasons.append(f"Giá trị hàng lớn ({int(round(ml_price * 5000)):,} ₫)".replace(",", "."))
        else:
            reasons.append(f"Giá trị lớn ({ml_price:.0f} ≥ mốc {price_p75:.0f})")
    if not reasons:
        reasons.append("Các chỉ số đơn nằm trong ngưỡng an toàn thông thường")
    return reasons[:2]


@app.route("/health", methods=["GET"])
def health():
    try:
        loaded = load_artifact()
        return jsonify(
            {"status": "ok", "model_version": loaded["model_version"]}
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

    # Tự nhận diện đơn nhập theo thang VNĐ và quy đổi về thang Olist để không lệch phân phối ML
    is_vnd = (total_freight >= 5000.0) or (total_price >= 10000.0)
    ml_price = total_price / 5000.0 if is_vnd else total_price
    ml_freight = total_freight / 5000.0 if is_vnd else total_freight

    loaded = load_artifact()
    stats = loaded["feature_stats"]
    metrics = load_metrics()

    high_th = float(data.get("high_threshold") or stats["risk_high_threshold"])
    med_th = float(data.get("medium_threshold") or stats["risk_medium_threshold"])
    baseline_rate = float(metrics.get("test_late_rate", 0.0349))

    day_of_week = float(purchased_dt.day_of_week)
    features = pd.DataFrame(
        [
            {
                "purchase_hour": float(purchased_dt.hour),
                "purchase_dayofweek": day_of_week,
                "purchase_month": float(purchased_dt.month),
                "is_weekend": float(day_of_week >= 5),
                "item_count": float(item_count),
                "total_price": ml_price,
                "total_freight": ml_freight,
                "promised_days": float(promised_days),
                "freight_ratio": ml_freight / (ml_price + 1.0),
                "freight_per_day": ml_freight / (promised_days + 1.0),
                "price_per_item": ml_price / max(item_count, 1),
                "freight_per_item": ml_freight / max(item_count, 1),
                "is_short_deadline": float(promised_days <= 7),
            }
        ]
    )[loaded["feature_columns"]]

    score = float(loaded["model"].predict_proba(features)[0, 1])
    rel_risk = round(score / baseline_rate, 2) if baseline_rate > 0 else 1.0

    return jsonify(
        {
            "order_code": str(data["order_code"]),
            "risk_score": round(score, 4),
            "risk_level": classify_level(score, high_th, med_th),
            "reasons": explain_reasons(ml_price, ml_freight, promised_days, item_count, stats, is_vnd),
            "relative_risk": rel_risk,
            "baseline_rate": baseline_rate,
            "thresholds_used": {"high": round(high_th, 4), "medium": round(med_th, 4)},
            "model_version": loaded["model_version"],
        }
    ), 200


if __name__ == "__main__":
    load_artifact()
    app.run(host="127.0.0.1", port=8000, debug=False)
