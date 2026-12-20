import json
from pathlib import Path
import joblib
import numpy as np
import pandas as pd
from sklearn.ensemble import HistGradientBoostingClassifier
from sklearn.metrics import roc_auc_score


BASE_DIR = Path(__file__).resolve().parent.parent
RAW_DIR = BASE_DIR / "data" / "raw"
DATA_DIR = BASE_DIR / "data"
MODEL_DIR = Path(__file__).resolve().parent / "model"
MODEL_DIR.mkdir(parents=True, exist_ok=True)


def find_dataset_file(stem: str) -> Path:
    for ext in (".csv", ".csv.gz"):
        candidate = RAW_DIR / f"{stem}{ext}"
        if candidate.exists():
            return candidate
    raise FileNotFoundError(
        f"Khong tim thay {stem}.csv hoac {stem}.csv.gz trong {RAW_DIR}"
    )


def build_features(df: pd.DataFrame) -> pd.DataFrame:
    purchased_dt = pd.to_datetime(df["order_purchase_timestamp"])
    day_of_week = purchased_dt.dt.day_of_week
    item_count = df["item_count"].astype(float)
    total_price = df["total_price"].astype(float)
    total_freight = df["total_freight"].astype(float)
    promised_days = df["promised_days"].astype(float)

    return pd.DataFrame(
        {
            "purchase_hour": purchased_dt.dt.hour.astype(float),
            "purchase_dayofweek": day_of_week.astype(float),
            "purchase_month": purchased_dt.dt.month.astype(float),
            "is_weekend": (day_of_week >= 5).astype(float),
            "item_count": item_count,
            "total_price": total_price,
            "total_freight": total_freight,
            "promised_days": promised_days,
            "freight_ratio": total_freight / (total_price + 1.0),
            "freight_per_day": total_freight / (promised_days + 1.0),
            "price_per_item": total_price / np.maximum(item_count, 1.0),
            "freight_per_item": total_freight / np.maximum(item_count, 1.0),
            "is_short_deadline": (promised_days <= 7).astype(float),
        }
    )


def main() -> None:
    orders_path = find_dataset_file("olist_orders_dataset")
    items_path = find_dataset_file("olist_order_items_dataset")

    print(f"Doc du lieu tu:\n  - {orders_path}\n  - {items_path}")
    orders = pd.read_csv(orders_path)
    items = pd.read_csv(items_path)

    # 1. Tong hop bang order_items theo order_id
    item_agg = (
        items.groupby("order_id", as_index=False)
        .agg(
            item_count=("order_item_id", "count"),
            total_price=("price", "sum"),
            total_freight=("freight_value", "sum"),
        )
    )

    # 2. Ghep orders va order_items theo order_id
    merged = orders.merge(item_agg, on="order_id", how="inner")

    merged["order_purchase_timestamp"] = pd.to_datetime(
        merged["order_purchase_timestamp"], errors="coerce"
    )
    merged["order_estimated_delivery_date"] = pd.to_datetime(
        merged["order_estimated_delivery_date"], errors="coerce"
    )
    merged["order_delivered_customer_date"] = pd.to_datetime(
        merged["order_delivered_customer_date"], errors="coerce"
    )

    # Loai cac dong thieu ngay dat hoac ngay hen
    merged = merged.dropna(
        subset=["order_purchase_timestamp", "order_estimated_delivery_date"]
    ).copy()

    # Tinh so ngay hen giao (chi dung thong tin luc dat)
    merged["promised_days"] = (
        merged["order_estimated_delivery_date"].dt.normalize()
        - merged["order_purchase_timestamp"].dt.normalize()
    ).dt.days

    # Loai ban ghi bat hop le (han giao truoc ngay dat)
    merged = merged[merged["promised_days"] >= 0].copy()

    # 3. Tach don huy hoac thieu ngay giao khoi tap co nhan de thu nghiep vu
    is_labeled = (merged["order_status"] == "delivered") & (
        merged["order_delivered_customer_date"].notna()
    )
    business_test_df = merged[~is_labeled].copy()
    labeled_df = merged[is_labeled].copy()

    # Luu 50 don huy/thieu ngay mau de test nghiep vu web sau nay
    business_sample = business_test_df[
        [
            "order_id",
            "order_status",
            "order_purchase_timestamp",
            "order_estimated_delivery_date",
            "item_count",
            "total_price",
            "total_freight",
        ]
    ].head(50)
    business_sample.to_csv(DATA_DIR / "business_test_orders.csv", index=False)

    # 4. Gan nhan tre theo NGAY: ngay giao thuc te > ngay hen giao
    labeled_df["is_late"] = (
        labeled_df["order_delivered_customer_date"].dt.normalize()
        > labeled_df["order_estimated_delivery_date"].dt.normalize()
    ).astype(int)

    # 5. Chia tap train/test theo moc thoi gian dat hang (80% cu / 20% moi)
    labeled_df = labeled_df.sort_values("order_purchase_timestamp").reset_index(
        drop=True
    )
    split_idx = int(len(labeled_df) * 0.8)
    train_df = labeled_df.iloc[:split_idx].copy()
    test_df = labeled_df.iloc[split_idx:].copy()
    cutoff_timestamp = str(test_df["order_purchase_timestamp"].iloc[0])

    X_train = build_features(train_df)
    y_train = train_df["is_late"].values
    X_test = build_features(test_df)
    y_test = test_df["is_late"].values

    # 6. Huan luyen mo hinh phan loai xac suat giao tre
    model = HistGradientBoostingClassifier(
        max_iter=250,
        learning_rate=0.04,
        max_depth=4,
        min_samples_leaf=20,
        l2_regularization=1.0,
        random_state=42,
    )
    model.fit(X_train, y_train)

    test_probs = model.predict_proba(X_test)[:, 1]
    roc_auc = float(roc_auc_score(y_test, test_probs))

    # 7. Danh gia Top-20 so voi Baseline (uu tien don co thoi han giao ngan nhat)
    eval_df = test_df[
        [
            "order_id",
            "order_purchase_timestamp",
            "order_estimated_delivery_date",
            "order_delivered_customer_date",
            "item_count",
            "total_price",
            "total_freight",
            "promised_days",
            "is_late",
        ]
    ].copy()
    eval_df["risk_score"] = test_probs

    top20_model = eval_df.sort_values("risk_score", ascending=False).head(20)
    top20_model_late = int(top20_model["is_late"].sum())

    top20_baseline = eval_df.sort_values(
        ["promised_days", "order_purchase_timestamp"], ascending=[True, True]
    ).head(20)
    top20_baseline_late = int(top20_baseline["is_late"].sum())

    # 8. Chon 1 ca du bao dung (diem cao & thuc te tre) va 1 ca chua dat (diem cao nhung giao dung han)
    correct_case = (
        eval_df[eval_df["is_late"] == 1]
        .sort_values("risk_score", ascending=False)
        .iloc[0]
    )
    wrong_case = (
        eval_df[eval_df["is_late"] == 0]
        .sort_values("risk_score", ascending=False)
        .iloc[0]
    )

    def serialize_case(row: pd.Series) -> dict:
        return {
            "order_id": str(row["order_id"]),
            "purchased_at": str(row["order_purchase_timestamp"]),
            "promised_date": str(row["order_estimated_delivery_date"].date()),
            "delivered_at": str(row["order_delivered_customer_date"]),
            "item_count": int(row["item_count"]),
            "total_price": round(float(row["total_price"]), 2),
            "total_freight": round(float(row["total_freight"]), 2),
            "promised_days": int(row["promised_days"]),
            "risk_score": round(float(row["risk_score"]), 4),
            "actual_is_late": int(row["is_late"]),
        }

    # Luu thong ke phan vi de sinh ly do giai thich ngan khi du bao
    feature_stats = {
        "freight_p75": float(train_df["total_freight"].quantile(0.75)),
        "price_p75": float(train_df["total_price"].quantile(0.75)),
        "promised_days_p25": float(train_df["promised_days"].quantile(0.25)),
        "risk_high_threshold": float(np.quantile(test_probs, 0.85)),
        "risk_medium_threshold": float(np.quantile(test_probs, 0.60)),
    }

    artifact = {
        "model": model,
        "model_version": "v1.0.0",
        "feature_columns": list(X_train.columns),
        "feature_stats": feature_stats,
    }
    joblib.dump(artifact, MODEL_DIR / "delay_model.joblib")

    metrics = {
        "total_merged_orders": int(len(merged)),
        "labeled_delivered_orders": int(len(labeled_df)),
        "unlabeled_business_test_orders": int(len(business_test_df)),
        "train_size": int(len(train_df)),
        "test_size": int(len(test_df)),
        "time_split_cutoff": cutoff_timestamp,
        "test_late_rate": round(float(y_test.mean()), 4),
        "roc_auc": round(roc_auc, 4),
        "top20_model_late_count": top20_model_late,
        "top20_baseline_shortest_deadline_late_count": top20_baseline_late,
        "thresholds": {
            "high": round(feature_stats["risk_high_threshold"], 4),
            "medium": round(feature_stats["risk_medium_threshold"], 4),
        },
        "example_correct_case": serialize_case(correct_case),
        "example_incorrect_case": serialize_case(wrong_case),
    }

    with open(MODEL_DIR / "metrics.json", "w", encoding="utf-8") as f:
        json.dump(metrics, f, ensure_ascii=False, indent=2)

    print("\n=== KET QUA HUAN LUYEN & DANH GIA ===")
    print(json.dumps(metrics, ensure_ascii=False, indent=2))
    print(f"\nDa luu mo hinh tai: {MODEL_DIR / 'delay_model.joblib'}")


if __name__ == "__main__":
    main()