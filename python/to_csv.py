"""F2.2 (phần đọc tệp): chuyển NetCDF Copernicus GLORYS12V1 (thetao, so, uo, vo, tầng mặt, theo tháng) sang CSV nhập F2.3.

Cách gọi: python3 to_csv.py <vào.nc> <ra.csv> [--anchor-lat LAT --anchor-lon LON --anchor-row R --anchor-col C]
- Hàng/cột tính theo ô neo: row = R + round((lat - LAT) / bước), col = C + round((lon - LON) / bước),
  để cùng một ô biển luôn có cùng (row, col) trong một vùng dù nhập từ tệp nào. Không có ô neo → neo góc tây nam của tệp.
  Ô nằm phía tây nam ô neo (hàng/cột âm) bị bỏ qua và đếm ở "outside".
- Đọc NetCDF4 (HDF5) bằng h5py, NetCDF3 cổ điển bằng scipy; tự giải nén scale_factor, add_offset, _FillValue.
- Bỏ ô-tháng thiếu thetao hoặc so (ô đất liền); uo, vo thiếu để trống. Lấy tầng sâu đầu tiên (tầng mặt).
Đầu ra (stdout, JSON): {"rows", "months", "cells", "dropped", "outside", "step", "period_from", "period_to", "depth"};
lỗi: {"error": "..."} và mã thoát 2.
"""
import argparse
import csv
import json
import os
import re
import sys
from datetime import datetime, timedelta

import numpy as np

VARS = ("thetao", "so", "uo", "vo")
UNIT_SECONDS = {"second": 1, "seconds": 1, "minute": 60, "minutes": 60, "hour": 3600, "hours": 3600, "day": 86400, "days": 86400}


class Bad(Exception):
    pass


def attr(a, k, default=None):
    v = a.get(k, default)
    if isinstance(v, bytes):
        return v.decode()
    if isinstance(v, np.ndarray):
        return v.item() if v.size == 1 else v
    return v


def decode(raw, attrs):
    """Giải nén biến đóng gói: giá trị trống → NaN, rồi * scale_factor + add_offset."""
    x = np.asarray(raw, dtype=np.float64)
    fill = attr(attrs, "_FillValue", attr(attrs, "missing_value"))
    if fill is not None:
        x[np.asarray(raw) == fill] = np.nan
    return x * float(attr(attrs, "scale_factor", 1.0)) + float(attr(attrs, "add_offset", 0.0))


def months(values, units):
    m = re.match(r"\s*(\w+)\s+since\s+(\d{4}-\d{1,2}-\d{1,2})(?:[ T](\d{1,2}:\d{2}(?::\d{2})?))?", units or "")
    if not m or m.group(1).lower() not in UNIT_SECONDS:
        raise Bad(f"Không hiểu đơn vị thời gian: {units!r}")
    base = datetime.fromisoformat(m.group(2) + "T" + (m.group(3) or "00:00:00").rjust(8, "0"))
    step = UNIT_SECONDS[m.group(1).lower()]
    return [(base + timedelta(seconds=float(v) * step)).strftime("%Y-%m") for v in np.asarray(values).ravel()]


def read(path):
    with open(path, "rb") as fh:
        magic = fh.read(4)
    if magic == b"\x89HDF":
        try:
            import h5py
        except ImportError as e:
            raise Bad("Máy chủ thiếu thư viện h5py để đọc NetCDF4.") from e
        f = h5py.File(path, "r")
        get = lambda k: (f[k][()], dict(f[k].attrs)) if k in f else None  # noqa: E731
    elif magic[:3] == b"CDF":
        from scipy.io import netcdf_file

        f = netcdf_file(path, "r", mmap=False, maskandscale=False)
        get = lambda k: (f.variables[k].data.copy(), dict(f.variables[k]._attributes)) if k in f.variables else None  # noqa: E731
    else:
        raise Bad("Tệp không phải NetCDF (thiếu chữ ký HDF5 hoặc CDF).")
    alias = {"latitude": ("latitude", "lat"), "longitude": ("longitude", "lon"), "time": ("time",), "depth": ("depth",)}
    out = {}
    for k in ("time", "latitude", "longitude", "depth", *VARS):
        for name in alias.get(k, (k,)):
            v = get(name)
            if v is not None:
                out[k] = v
                break
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("src")
    ap.add_argument("dst")
    ap.add_argument("--anchor-lat", type=float)
    ap.add_argument("--anchor-lon", type=float)
    ap.add_argument("--anchor-row", type=int, default=0)
    ap.add_argument("--anchor-col", type=int, default=0)
    a = ap.parse_args()

    d = read(a.src)
    missing = [k for k in ("time", "latitude", "longitude", *VARS) if k not in d]
    if missing:
        raise Bad("Tệp thiếu biến: " + ", ".join(missing) + ". Cần thetao, so, uo, vo theo time, latitude, longitude.")
    lat = np.asarray(d["latitude"][0], dtype=np.float64).ravel()
    lon = np.asarray(d["longitude"][0], dtype=np.float64).ravel()
    times = months(d["time"][0], attr(d["time"][1], "units"))
    if len(set(times)) != len(times):
        raise Bad("Có hai mốc thời gian cùng tháng: cần dữ liệu trung bình tháng (P1M-m).")
    if len(lat) < 2 or len(lon) < 2:
        raise Bad("Lưới quá nhỏ (cần ít nhất 2 × 2 ô).")
    step = float(np.median(np.abs(np.diff(lat))))
    if not 0.01 < step < 1:
        raise Bad(f"Bước lưới bất thường: {step}.")

    data = {}
    for k in VARS:
        raw, attrs = d[k]
        x = decode(raw, attrs)
        if x.ndim == 4:
            x = x[:, 0]  # (time, depth, lat, lon) → tầng mặt
        if x.shape != (len(times), len(lat), len(lon)):
            raise Bad(f"Biến {k} có kích thước {list(x.shape)}, cần (time, [depth,] latitude, longitude).")
        data[k] = x
    depth = float(np.asarray(d["depth"][0]).ravel()[0]) if "depth" in d else None

    # Không có ô neo (vùng chưa có dữ liệu): neo ở góc tây nam của tệp, hàng/cột bắt đầu từ 0.
    anchor_lat = lat.min() if a.anchor_lat is None else a.anchor_lat
    anchor_lon = lon.min() if a.anchor_lon is None else a.anchor_lon
    rows_idx = a.anchor_row + np.rint((lat - anchor_lat) / step).astype(int)
    cols_idx = a.anchor_col + np.rint((lon - anchor_lon) / step).astype(int)

    n = dropped = outside = 0
    cells = set()
    used = set()
    fmt = lambda v: "" if np.isnan(v) else f"{round(float(v), 4):.4f}".rstrip("0").rstrip(".")  # noqa: E731
    with open(a.dst, "w", newline="", encoding="utf-8") as out:
        w = csv.writer(out)
        w.writerow(["time", "row", "col", "latitude", "longitude", *VARS])
        for t, month in enumerate(times):
            for i, la in enumerate(lat):
                for j, lo in enumerate(lon):
                    if rows_idx[i] < 0 or cols_idx[j] < 0:  # nằm phía tây nam ô neo, ngoài lưới của vùng
                        outside += 1
                        continue
                    th, s = data["thetao"][t, i, j], data["so"][t, i, j]
                    if np.isnan(th) or np.isnan(s):
                        dropped += 1
                        continue
                    w.writerow([month, int(rows_idx[i]), int(cols_idx[j]), fmt(la), fmt(lo), fmt(th), fmt(s), fmt(data["uo"][t, i, j]), fmt(data["vo"][t, i, j])])
                    n += 1
                    cells.add((i, j))
                    used.add(month)
    if not n:
        raise Bad("Không có ô biển nào có đủ nhiệt độ và độ mặn.")
    print(json.dumps({"rows": n, "months": len(used), "cells": len(cells), "dropped": dropped, "outside": outside, "step": round(step, 6),
                      "period_from": min(used), "period_to": max(used), "depth": depth}))


if __name__ == "__main__":
    os.environ.setdefault("HDF5_DISABLE_VERSION_CHECK", "2")
    try:
        main()
    except Bad as e:
        print(json.dumps({"error": str(e)}, ensure_ascii=False))
        sys.exit(2)
    except (OSError, KeyError, ValueError) as e:
        print(json.dumps({"error": f"Không đọc được tệp NetCDF: {e}"}, ensure_ascii=False))
        sys.exit(2)
