"""F5.1 - chỉ số đánh giá phân cụm (Python chỉ làm việc phụ trợ, theo nguyên tắc dự án).

Đầu vào (tệp JSON, đường dẫn ở tham số 1):
  {"cells": [[row, col], ...], "runs": [{"run_id": 1, "features": [[zT, zS], ...], "labels": [0, -1, ...], "cells"?: [[row, col], ...]}]}
  "cells" trong từng run (tùy chọn) thay cho "cells" chung: lô nhiều tháng gom vào một lần gọi (10.2 #7).
Đầu ra (stdout, JSON): [{"run_id", "n_clusters", "noise_ratio", "silhouette", "davies_bouldin", "spatial_fragments",
  "within_cluster_sd", "largest_cluster_ratio"}]

- Silhouette, Davies-Bouldin (scikit-learn) tính trên các ô không phải nhiễu; dưới 2 cụm thì null (F5.1).
  Hai chỉ số này chỉ đo trên (zT, zS) nên thiên về phương pháp không ràng buộc không gian: hai vùng nước giống nhau nhưng
  nằm xa nhau bị tách thành 2 cụm thì bị trừ điểm. Đọc kèm các chỉ số dưới (tiêu chí chốt 2026-12-14).
- features là (zT, zS) chung cho cả 3 phương pháp để chỉ số so sánh được với nhau (F5.2).
- spatial_fragments: số mảnh liên thông trung bình của mỗi cụm trên lưới ô biển kề 8 hướng (1 = liền khối);
  0 khi không có cụm nào. Kề chéo theo đúng quy tắc cạnh chéo của mạng lưới (F3.2, NetworkBuilder): không tính khi
  cả hai ô bên cạnh đều là đất liền. Đổi từ 4 hướng ngày 2026-12-16: 4 hướng đếm cụm nối qua góc thành nhiều mảnh.
- within_cluster_sd: độ lệch chuẩn trong cụm = sqrt(tổng bình phương khoảng cách từ ô tới tâm cụm của nó / số ô không nhiễu),
  đơn vị z; thấp hơn = cụm đồng nhất hơn về T, S. Một cụm phủ cả vùng cho giá trị gần sqrt(2). Không có cụm: null.
- largest_cluster_ratio: số ô của cụm lớn nhất / tổng số ô (kể cả nhiễu); gần 1 = gần như cả vùng là một cụm. Không có cụm: 0.
"""
import json
import sys

import numpy as np
from sklearn.metrics import davies_bouldin_score, silhouette_score


NEIGHBORS_8 = ((1, 0), (-1, 0), (0, 1), (0, -1), (1, 1), (1, -1), (-1, 1), (-1, -1))


def fragments(cells, labels):
    index = {(r, c): i for i, (r, c) in enumerate(cells)}
    clusters = sorted({k for k in labels if k >= 0})
    if not clusters:
        return 0.0
    counts = []
    for k in clusters:
        members = {i for i, lab in enumerate(labels) if lab == k}
        seen, parts = set(), 0
        for s in members:
            if s in seen:
                continue
            parts += 1
            stack = [s]
            seen.add(s)
            while stack:
                r, c = cells[stack.pop()]
                for dr, dc in NEIGHBORS_8:
                    j = index.get((r + dr, c + dc))
                    if j is None or j not in members or j in seen:
                        continue
                    if dr and dc and (r + dr, c) not in index and (r, c + dc) not in index:
                        continue  # chéo vắt qua mũi đất
                    seen.add(j)
                    stack.append(j)
        counts.append(parts)
    return float(np.mean(counts))


def evaluate(cells, run):
    labels = np.asarray(run["labels"], dtype=int)
    x = np.asarray(run["features"], dtype=float)
    mask = labels >= 0
    k = len(set(labels[mask].tolist()))
    sil = db = None
    if k >= 2 and mask.sum() > k:
        sil = float(silhouette_score(x[mask], labels[mask]))
        db = float(davies_bouldin_score(x[mask], labels[mask]))
    return {
        "run_id": run["run_id"],
        "n_clusters": k,
        "noise_ratio": float((~mask).mean()) if len(labels) else 0.0,
        "silhouette": sil,
        "davies_bouldin": db,
        "spatial_fragments": fragments([tuple(c) for c in cells], labels.tolist()),
        "within_cluster_sd": within_cluster_sd(x[mask], labels[mask]),
        "largest_cluster_ratio": float(np.bincount(labels[mask]).max() / len(labels)) if k else 0.0,
    }


def within_cluster_sd(x, labels):
    if len(labels) == 0:
        return None
    ss = sum(float(((x[labels == k] - x[labels == k].mean(axis=0)) ** 2).sum()) for k in np.unique(labels))
    return float(np.sqrt(ss / len(labels)))


def main(path):
    with open(path) as f:
        data = json.load(f)
    json.dump([evaluate(r.get("cells", data.get("cells", [])), r) for r in data["runs"]], sys.stdout)


if __name__ == "__main__":
    main(sys.argv[1])
