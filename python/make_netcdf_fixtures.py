"""Sinh tệp NetCDF nhỏ cho tests/Feature/NetcdfImportTest.php (F2.2), cùng cách đóng gói như GLORYS12V1:
int16 + scale_factor/add_offset + _FillValue -32767, chiều (time, depth, latitude, longitude), thời gian "hours since 1950-01-01".
Lưới 4 × 3 ô từ (10.5, 108.8333), 3 tháng 2020-01..03; ô (0, 0) là đất liền (trống), ô (1, 2) thiếu uo, vo tháng 2.
Chạy: python3 python/make_netcdf_fixtures.py tests/fixtures/netcdf
"""
import os
import sys
from datetime import datetime

import numpy as np

FILL = -32767
LAT = np.array([10.5 + i / 12 for i in range(4)], dtype=np.float32)
LON = np.array([108.833336 + j / 12 for j in range(3)], dtype=np.float32)
TIME = np.array([(datetime(2020, m, 1) - datetime(1950, 1, 1)).total_seconds() / 3600 for m in (1, 2, 3)])
PACK = {"thetao": (0.0007324442267417908, 21.0), "so": (0.0015259254723787308, -0.0015259254723787308), "uo": (0.0006103701889514923, 0.0), "vo": (0.0006103701889514923, 0.0)}


def values():
    t, i, j = np.meshgrid(range(3), range(4), range(3), indexing="ij")
    real = {"thetao": 26.0 + 0.5 * t + 0.1 * i - 0.05 * j, "so": 33.5 + 0.01 * i + 0.02 * j, "uo": -0.2 + 0.01 * j + 0 * t, "vo": 0.1 - 0.01 * i + 0 * t}
    out = {}
    for k, (scale, off) in PACK.items():
        packed = np.rint((real[k] - off) / scale).astype(np.int16)
        packed[:, 0, 0] = FILL
        if k in ("uo", "vo"):
            packed[1, 1, 2] = FILL
        out[k] = packed[:, None, :, :]  # thêm chiều depth
    return out


def hdf5(path, drop=()):
    import h5py

    with h5py.File(path, "w") as f:
        f["time"] = TIME
        f["time"].attrs["units"] = b"hours since 1950-01-01"
        f["depth"] = np.array([0.494025], dtype=np.float32)
        f["latitude"] = LAT
        f["longitude"] = LON
        for k, v in values().items():
            if k in drop:
                continue
            f[k] = v
            scale, off = PACK[k]
            f[k].attrs["scale_factor"] = np.array([scale])
            f[k].attrs["add_offset"] = np.array([off])
            f[k].attrs["_FillValue"] = np.array([FILL], dtype=np.int16)


def netcdf3(path):
    from scipy.io import netcdf_file

    f = netcdf_file(path, "w")
    for name, n in (("time", 3), ("depth", 1), ("latitude", 4), ("longitude", 3)):
        f.createDimension(name, n)
    v = f.createVariable("time", "d", ("time",)); v[:] = TIME; v.units = "hours since 1950-01-01"
    v = f.createVariable("depth", "f", ("depth",)); v[:] = [0.494025]
    v = f.createVariable("latitude", "f", ("latitude",)); v[:] = LAT
    v = f.createVariable("longitude", "f", ("longitude",)); v[:] = LON
    for k, data in values().items():
        v = f.createVariable(k, "h", ("time", "depth", "latitude", "longitude"))
        v[:] = data
        v.scale_factor, v.add_offset = PACK[k]
        v._FillValue = np.int16(FILL)
    f.close()


if __name__ == "__main__":
    os.environ.setdefault("HDF5_DISABLE_VERSION_CHECK", "2")
    out = sys.argv[1]
    os.makedirs(out, exist_ok=True)
    hdf5(os.path.join(out, "small.nc"))
    hdf5(os.path.join(out, "missing-vo.nc"), drop=("vo",))
    netcdf3(os.path.join(out, "small-nc3.nc"))
    print("ok")
