"""Sinh fixture đối chiếu cho test PHPUnit (mục 10.4): chạy sklearn.cluster.DBSCAN trên dữ liệu thật.

F4.3 (baseline) và F4.4 (spatial) tự cài trong PHP phải cho nhãn giống hệt sklearn trên cùng đặc trưng, tham số.
Đặc trưng theo DbscanService (PHP): z-score theo tháng (độ lệch chuẩn tổng thể, ddof=0), nhân trọng số:
  baseline: [w_t*zT, w_s*zS]        spatial: [w_t*zT, w_s*zS, w_x*zLat, w_x*zLon]
Thứ tự ô: tăng dần theo (row, col). algorithm='brute' để láng giềng duyệt theo thứ tự chỉ số như bản PHP.

Dùng: python3 python/make_sklearn_fixtures.py <khanh_hoa_2020_2024.csv> tests/fixtures/sklearn
"""
import json
import os
import sys

import numpy as np
import pandas as pd
import sklearn
from sklearn.cluster import DBSCAN

CASES = [
    ("2023-07", "baseline", 0.10, 8, 1.0, 1.0, 0.0),
    ("2023-07", "baseline", 0.12, 6, 1.5, 0.5, 0.0),
    ("2024-01", "baseline", 0.20, 8, 1.0, 1.0, 0.0),
    ("2023-07", "spatial", 0.20, 10, 1.0, 1.0, 0.5),
    ("2024-01", "spatial", 0.25, 10, 1.0, 1.0, 0.5),
]


def zscore(a):
    sd = a.std(ddof=0)
    return (a - a.mean()) / (sd if sd else 1.0)


def main(src, out):
    df = pd.read_csv(src).dropna(subset=["thetao", "so"])
    os.makedirs(out, exist_ok=True)
    for month, method, eps, min_pts, w_t, w_s, w_x in CASES:
        m = df[df.time == month].sort_values(["row", "col"])
        t, s = m.thetao.to_numpy(), m.so.to_numpy()
        lat, lon = m.latitude.to_numpy(), m.longitude.to_numpy()
        cols = [w_t * zscore(t), w_s * zscore(s)]
        if method == "spatial":
            cols += [w_x * zscore(lat), w_x * zscore(lon)]
        labels = DBSCAN(eps=eps, min_samples=min_pts, algorithm="brute").fit_predict(np.column_stack(cols))
        name = f"{method}-{month}-eps{eps}-m{min_pts}-w{w_t}-{w_s}-{w_x}.json"
        with open(os.path.join(out, name), "w") as f:
            json.dump({
                "sklearn": sklearn.__version__, "month": month, "method": method, "eps": eps, "min_pts": min_pts,
                "w_t": w_t, "w_s": w_s, "w_x": w_x,
                "cells": [[int(r), int(c), float(a), float(b), float(x), float(y)]
                          for r, c, a, b, x, y in zip(m.row, m.col, lat, lon, t, s)],
                "labels": labels.tolist(),
            }, f, separators=(",", ":"))
        print(f"{name}: {len(labels)} ô, {labels.max() + 1} cụm, nhiễu {(labels == -1).mean():.2%}")


if __name__ == "__main__":
    main(sys.argv[1], sys.argv[2])
