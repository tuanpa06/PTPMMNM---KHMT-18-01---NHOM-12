from pathlib import Path
import joblib
import pandas as pd
from flask import Flask, jsonify, request


MODEL_PATH = Path(__file__).resolve().parent / "model" / "delay_model.joblib"

app = Flask(__name__)
app.json.ensure_ascii = False
artifact = None


def load_artifact():
    global artifact
    if artifact is None:
        if not MODEL_PATH.exists():
            raise FileNotFoundError(
                f"Chua co file mo hinh tai {MODEL_PATH}. Hay chay python train.py truoc."
            )
        artifact = joblib.load(MODEL_PATH)
    return artifact


def classify_level(score: float, stats: dict) -> str:
    if score >= stats["risk_high_threshold"]:
        return "high"
    if score >= stats["risk_medium_threshold"]:
        return "medium"
    return "low"


def explain_reasons(payload: dict, stats: dict) -> list[str]:
    reasons = []
    if float(payload["total_freight"]) >= stats["freight_p75"]:
        reasons.append("Phí vận chuyển cao")
    if int(payload["promised_days"]) <= stats["promised_days_p25"]:
        reasons.append("Thời gian hẹn giao ngắn")
    if int(payload["item_count"]) >= 3:
        reasons.append("Đơn nhiều mặt hàng")
    if float(payload["total_price"]) >= stats["price_p75"]:
        reasons.append("Giá trị đơn hàng lớn")
    if not reasons:
        reasons.append("Đặc trưng đơn ở mức thông thường")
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

    loaded = load_artifact()
    day_of_week = float(purchased_dt.day_of_week)
    features = pd.DataFrame(
        [
            {
                "purchase_hour": float(purchased_dt.hour),
                "purchase_dayofweek": day_of_week,
                "purchase_month": float(purchased_dt.month),
                "is_weekend": float(day_of_week >= 5),
                "item_count": float(item_count),
                "total_price": total_price,
                "total_freight": total_freight,
                "promised_days": float(promised_days),
                "freight_ratio": total_freight / (total_price + 1.0),
                "freight_per_day": total_freight / (promised_days + 1.0),
                "price_per_item": total_price / max(item_count, 1),
                "freight_per_item": total_freight / max(item_count, 1),
                "is_short_deadline": float(promised_days <= 7),
            }
        ]
    )[loaded["feature_columns"]]

    score = float(loaded["model"].predict_proba(features)[0, 1])
    stats = loaded["feature_stats"]

    return jsonify(
        {
            "order_code": str(data["order_code"]),
            "risk_score": round(score, 4),
            "risk_level": classify_level(score, stats),
            "reasons": explain_reasons(data, stats),
            "model_version": loaded["model_version"],
        }
    ), 200


if __name__ == "__main__":
    load_artifact()
    app.run(host="127.0.0.1", port=8000, debug=False)