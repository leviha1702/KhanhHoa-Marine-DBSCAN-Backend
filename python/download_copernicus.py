"""F2.2 (tải trực tiếp): tải GLORYS12V1 theo tháng (thetao, so, uo, vo, tầng mặt) cho khung một vùng ra tệp NetCDF.

Cách gọi: <venv>/bin/python download_copernicus.py --dataset ID --lon-min X --lon-max X --lat-min Y --lat-max Y
          --from YYYY-MM --to YYYY-MM --out tep.nc
Tài khoản lấy từ biến môi trường COPERNICUSMARINE_SERVICE_USERNAME / COPERNICUSMARINE_SERVICE_PASSWORD (toolbox tự đọc).
Đầu ra (stdout, JSON, dòng cuối): {"file", "bytes", "dataset"}; lỗi: {"error", "code"} và mã thoát 2.
code: credentials (sai/thiếu tài khoản), network (mất mạng, hết giờ), request (khoảng tháng/khung ngoài dữ liệu), unknown.
"""
import argparse
import json
import os
import re
import sys
import warnings

VARS = ["thetao", "so", "uo", "vo"]
SURFACE_DEPTH = 0.49402499198913574  # tầng sâu đầu tiên của GLORYS12V1


def fail(code, message):
    print(json.dumps({"error": message, "code": code}, ensure_ascii=False))
    sys.exit(2)


def classify(exc):
    name = type(exc).__name__
    text = f"{name}: {exc}"
    low = text.lower()
    # BUG-R1-21: mã HTTP 401/403 đứng riêng, không khớp số trong tọa độ như 109.401
    if "credential" in low or "unauthori" in low or re.search(r"(?<![\d.])40[13](?!\d|\.\d)", low) or "login" in low:
        return "credentials", "Tài khoản Copernicus Marine không hợp lệ hoặc chưa cấu hình."
    if any(k in low for k in ("connection", "timeout", "timed out", "name resolution", "network", "max retries", "ssl")):
        return "network", "Không kết nối được tới Copernicus Marine (mạng hoặc dịch vụ đang lỗi). Thử lại sau."
    if any(k in low for k in ("out of", "outside", "coordinate", "not available", "no data", "dataset", "variable", "timeseries", "bounds")):
        return "request", f"Copernicus Marine từ chối yêu cầu: {str(exc)[:300]}"
    return "unknown", f"Tải từ Copernicus Marine thất bại: {text[:300]}"


def main():
    p = argparse.ArgumentParser()
    p.add_argument("--dataset", required=True)
    p.add_argument("--lon-min", type=float, required=True)
    p.add_argument("--lon-max", type=float, required=True)
    p.add_argument("--lat-min", type=float, required=True)
    p.add_argument("--lat-max", type=float, required=True)
    p.add_argument("--from", dest="month_from", required=True)
    p.add_argument("--to", dest="month_to", required=True)
    p.add_argument("--out", required=True)
    a = p.parse_args()

    if not os.environ.get("COPERNICUSMARINE_SERVICE_USERNAME") or not os.environ.get("COPERNICUSMARINE_SERVICE_PASSWORD"):
        fail("credentials", "Chưa cấu hình tài khoản Copernicus Marine (COPERNICUSMARINE_SERVICE_USERNAME/PASSWORD).")

    warnings.filterwarnings("ignore")
    try:
        import copernicusmarine
    except Exception as exc:  # thư viện chưa cài trong image
        fail("unknown", f"Không nạp được copernicusmarine: {exc}")

    out_dir, out_name = os.path.split(os.path.abspath(a.out))
    try:
        copernicusmarine.subset(
            dataset_id=a.dataset,
            variables=VARS,
            minimum_longitude=a.lon_min,
            maximum_longitude=a.lon_max,
            minimum_latitude=a.lat_min,
            maximum_latitude=a.lat_max,
            start_datetime=f"{a.month_from}-01T00:00:00",
            end_datetime=f"{a.month_to}-01T00:00:00",  # bản theo tháng gắn mốc ngày 01
            minimum_depth=SURFACE_DEPTH,
            maximum_depth=SURFACE_DEPTH,
            output_directory=out_dir,
            output_filename=out_name,
            file_format="netcdf",
            overwrite=True,
            disable_progress_bar=True,
        )
    except SystemExit:
        raise
    except BaseException as exc:
        code, message = classify(exc)
        print(f"{type(exc).__name__}: {exc}", file=sys.stderr)
        fail(code, message)

    if not os.path.exists(a.out) or os.path.getsize(a.out) == 0:
        fail("unknown", "Copernicus Marine không trả về tệp dữ liệu.")
    print(json.dumps({"file": a.out, "bytes": os.path.getsize(a.out), "dataset": a.dataset}, ensure_ascii=False))


if __name__ == "__main__":
    main()
