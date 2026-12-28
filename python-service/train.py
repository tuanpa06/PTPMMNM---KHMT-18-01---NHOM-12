import json
from pathlib import Path
import joblib
import numpy as np
import pandas as pd
from sklearn.ensemble import HistGradientBoostingClassifier, RandomForestClassifier
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import StandardScaler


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

    item_agg = (
        items.groupby("order_id", as_index=False)
        .agg(
            item_count=("order_item_id", "count"),
            total_price=("price", "sum"),
            total_freight=("freight_value", "sum"),
        )
    )

    merged = orders.merge(item_agg, on="order_id", how="inner")
    for col in (
        "order_purchase_timestamp",
        "order_estimated_delivery_date",
        "order_delivered_customer_date",
    ):
        merged[col] = pd.to_datetime(merged[col], errors="coerce")

    merged = merged.dropna(
        subset=["order_purchase_timestamp", "order_estimated_delivery_date"]
    ).copy()

    merged["promised_days"] = (
        merged["order_estimated_delivery_date"].dt.normalize()
        - merged["order_purchase_timestamp"].dt.normalize()
    ).dt.days
    merged = merged[merged["promised_days"] >= 0].copy()

    is_labeled = (merged["order_status"] == "delivered") & (
        merged["order_delivered_customer_date"].notna()
    )
    business_test_df = merged[~is_labeled].copy()
    labeled_df = merged[is_labeled].copy()

    business_test_df[
        [
            "order_id",
            "order_status",
            "order_purchase_timestamp",
            "order_estimated_delivery_date",
            "item_count",
            "total_price",
            "total_freight",
        ]
    ].head(50).to_csv(DATA_DIR / "business_test_orders.csv", index=False)

    labeled_df["is_late"] = (
        labeled_df["order_delivered_customer_date"].dt.normalize()
        > labeled_df["order_estimated_delivery_date"].dt.normalize()
    ).astype(int)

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

    candidates = {
        "LogisticRegression": Pipeline(
            [
                ("scaler", StandardScaler()),
                ("clf", LogisticRegression(max_iter=400, random_state=42)),
            ]
        ),
        "RandomForestClassifier": RandomForestClassifier(
            n_estimators=120,
            max_depth=8,
            min_samples_leaf=40,
            n_jobs=-1,
            random_state=42,
        ),
        "HistGradientBoostingClassifier": HistGradientBoostingClassifier(
            max_iter=250,
            learning_rate=0.04,
            max_depth=4,
            min_samples_leaf=20,
            l2_regularization=1.0,
            random_state=42,
        ),
    }

    comparison = []
    fitted = {}
    for name, clf in candidates.items():
        clf.fit(X_train, y_train)
        probs = clf.predict_proba(X_test)[:, 1]
        auc = float(roc_auc_score(y_test, probs))
        order_idx = np.argsort(-probs)
        t20 = int(y_test[order_idx[:20]].sum())
        comparison.append(
            {"model": name, "roc_auc": round(auc, 4), "top20_late": t20}
        )
        fitted[name] = (clf, probs, auc)
        print(f"  - {name}: ROC-AUC={auc:.4f}, Top-20={t20}/20")

    best_name = max(fitted.keys(), key=lambda k: fitted[k][2])
    model, test_probs, roc_auc = fitted[best_name]
    print(f"=> Chon mo hinh tot nhat: {best_name} (ROC-AUC={roc_auc:.4f})")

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

    top20_model_late = int(
        eval_df.sort_values("risk_score", ascending=False).head(20)["is_late"].sum()
    )
    top20_baseline_late = int(
        eval_df.sort_values(
            ["promised_days", "order_purchase_timestamp"], ascending=[True, True]
        )
        .head(20)["is_late"]
        .sum()
    )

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

    train_dt = pd.to_datetime(train_df["order_purchase_timestamp"])
    feature_stats = {
        "freight_p75": float(train_df["total_freight"].quantile(0.75)),
        "price_p75": float(train_df["total_price"].quantile(0.75)),
        "promised_days_p25": float(train_df["promised_days"].quantile(0.25)),
        "risk_high_threshold": float(np.quantile(test_probs, 0.85)),
        "risk_medium_threshold": float(np.quantile(test_probs, 0.60)),
        "medians": {
            "purchase_hour": float(train_dt.dt.hour.median()),
            "purchase_dayofweek": float(train_dt.dt.day_of_week.median()),
            "purchase_month": float(train_dt.dt.month.median()),
            "item_count": float(train_df["item_count"].median()),
            "total_price": float(train_df["total_price"].median()),
            "total_freight": float(train_df["total_freight"].median()),
            "promised_days": float(train_df["promised_days"].median()),
        },
    }

    artifact = {
        "model": model,
        "model_name": best_name,
        "model_version": "v2.0.0",
        "feature_columns": list(X_train.columns),
        "feature_stats": feature_stats,
    }
    joblib.dump(artifact, MODEL_DIR / "delay_model.joblib")

    metrics = {
        "selected_model": best_name,
        "model_comparison": comparison,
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
