<?php

namespace App\Http\Controllers\Api\V1;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: '0.1.0',
    title: 'KhanhHoa Marine DBSCAN API',
    description: "API hệ thống phân cụm vùng biển theo nhiệt độ và độ mặn (Đợt 1: tài khoản, dữ liệu, mạng lưới, bản đồ T/S).\n\n"
        ."**Xác thực trên Swagger (dev):** gọi `POST /api/v1/auth/token` với tài khoản thử, chép `token` vào nút **Authorize** (Bearer).\n"
        .'Giao diện React dùng cookie phiên Sanctum (`GET /sanctum/csrf-cookie` → `POST /api/v1/auth/login`).',
)]
#[OA\Server(url: L5_SWAGGER_CONST_HOST, description: 'Dev (Docker)')]
#[OA\SecurityScheme(securityScheme: 'bearerAuth', type: 'http', scheme: 'bearer', description: 'Token từ POST /api/v1/auth/token')]
#[OA\Tag(name: 'Hệ thống')]
#[OA\Tag(name: 'Xác thực', description: 'F1.1-F1.3')]
#[OA\Tag(name: 'Tài khoản', description: 'F1.4-F1.5 (admin)')]
#[OA\Tag(name: 'Vùng và dữ liệu', description: 'F2.1, F2.3-F2.6')]
#[OA\Tag(name: 'Mạng lưới', description: 'F3.1-F3.4')]
#[OA\Tag(name: 'Công khai', description: 'F6.1-F6.2, không cần đăng nhập')]
#[OA\Schema(schema: 'Error', properties: [
    new OA\Property(property: 'message', type: 'string'),
    new OA\Property(property: 'errors', type: 'object', nullable: true),
])]
#[OA\Schema(schema: 'User', properties: [
    new OA\Property(property: 'id', type: 'integer'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'email', type: 'string'),
    new OA\Property(property: 'role', type: 'string', enum: ['viewer', 'researcher', 'admin']),
    new OA\Property(property: 'is_active', type: 'boolean'),
    new OA\Property(property: 'locked_until', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'must_change_password', type: 'boolean'),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time', nullable: true, description: 'Xóa mềm (F1.4)'),
])]
#[OA\Schema(schema: 'Region', properties: [
    new OA\Property(property: 'id', type: 'integer'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'lat_min', type: 'number'), new OA\Property(property: 'lat_max', type: 'number'),
    new OA\Property(property: 'lon_min', type: 'number'), new OA\Property(property: 'lon_max', type: 'number'),
    new OA\Property(property: 'has_data', type: 'boolean'), new OA\Property(property: 'has_published', type: 'boolean'),
])]
#[OA\Schema(schema: 'DatasetVersion', properties: [
    new OA\Property(property: 'id', type: 'integer'), new OA\Property(property: 'region_id', type: 'integer'),
    new OA\Property(property: 'code', type: 'string'), new OA\Property(property: 'period_from', type: 'string', example: '2020-01'),
    new OA\Property(property: 'period_to', type: 'string'), new OA\Property(property: 'file_path', type: 'string'),
    new OA\Property(property: 'is_active', type: 'boolean'),
    new OA\Property(property: 'status', type: 'string', enum: ['importing', 'ready', 'failed']),
    new OA\Property(property: 'row_count', type: 'integer'), new OA\Property(property: 'import', type: 'object'),
])]
#[OA\Schema(schema: 'GridNetwork', properties: [
    new OA\Property(property: 'id', type: 'integer'), new OA\Property(property: 'region_id', type: 'integer'),
    new OA\Property(property: 'h', type: 'integer'), new OA\Property(property: 'connectivity', type: 'integer', enum: [4, 8]),
    new OA\Property(property: 'node_count', type: 'integer'), new OA\Property(property: 'edge_count', type: 'integer'),
    new OA\Property(property: 'status', type: 'string', enum: ['building', 'ready', 'failed']),
])]
final class OpenApi {}
