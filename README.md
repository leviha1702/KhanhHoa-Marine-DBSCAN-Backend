# KhanhHoa-Marine-DBSCAN-Backend

API Laravel 13 (PHP 8.4) của hệ thống phân cụm vùng biển theo nhiệt độ và độ mặn bằng DBSCAN cải tiến. Kiến trúc và lộ trình: repo chính `docs/02-ky-thuat/architecture.md`, `docs/03-san-pham/roadmap.md`.

**Đợt 1 (đã có):** F1.1-F1.5 tài khoản và phân quyền (Sanctum, 3 vai trò `viewer`/`researcher`/`admin`), F2.1 vùng, F2.3-F2.6 nhập CSV, tiền xử lý, thống kê, phiên bản dữ liệu, F3.1-F3.4 mạng lưới, F6.1-F6.2 API bản đồ công khai. Chưa có: F2.2, F4, F5, F6.3-F6.9, F1.6-F1.10.

## Chạy

Chạy bằng docker compose của repo `KhanhHoa-Marine-DBSCAN-INfra` (MySQL 8.4, Redis 7, MinIO, Nginx, worker hàng đợi):

```bash
cd ../KhanhHoa-Marine-DBSCAN-INfra
make dev      # dựng, migrate, seed tài khoản thử, kiểm /health
make test     # PHPUnit trên CSDL khdb_test (không chạm CSDL dev)
```

| Địa chỉ | Nội dung |
|---|---|
| http://localhost:8080/api/v1/health | Sức khỏe MySQL, Redis, MinIO |
| http://localhost:8080/api/documentation | Swagger (l5-swagger) |

## Xác thực

- Giao diện React: cookie phiên Sanctum (`GET /sanctum/csrf-cookie` → `POST /api/v1/auth/login`), cùng origin qua proxy.
- Swagger/công cụ (chỉ dev, `KHDB_DEV_TOKENS=true`): `POST /api/v1/auth/token` → chép `token` vào nút **Authorize**.
- Tài khoản thử do `DevAccountSeeder` tạo (chỉ khi `APP_ENV=local`): `admin@khdb.test`, `researcher@khdb.test`, `viewer@khdb.test`; mật khẩu lấy từ `SEED_*_PASSWORD` trong `.env`.

## Cấu trúc

```
app/Http/Controllers/Api/V1/   Auth, User, Region, DatasetVersion, DataStats, Network, Public, Health, OpenApi
app/Services/                  Auth/LoginService, Audit/AuditLogger, Import/CsvImporter, Grid/GridService, Grid/NetworkBuilder
app/Jobs/                      ImportDatasetJob, BuildNetworkJob (hàng đợi maintenance)
config/permissions.php         ma trận quyền mục 7 → Gate
database/migrations/           bảng ERD của đợt 1: users, audit_logs, regions, dataset_versions, cells, observations, grid_networks, grid_edges
tests/Feature/                 xác thực, ma trận vai trò, tài khoản, nhập dữ liệu, mạng lưới, API công khai, dữ liệu thật, MinIO thật
```
