<?php

return [
    // Cấp token Bearer qua POST /api/v1/auth/token cho Swagger/công cụ. Chỉ bật ở dev; prod để false.
    'dev_tokens' => (bool) env('KHDB_DEV_TOKENS', false) && env('APP_ENV') !== 'production',

    // BUG-R1-12: giới hạn chung mỗi phút cho mỗi người dùng (hoặc IP khi chưa đăng nhập) trên toàn bộ /api
    'api_rate_per_minute' => (int) env('KHDB_API_RATE_PER_MINUTE', 600),
    // F1.8: số phản hồi tối đa mỗi giờ từ một IP (mặc định 5 theo nghiệp vụ; chỉ nâng tạm khi chạy E2E lặp trên Dev).
    'feedback_per_hour' => (int) env('KHDB_FEEDBACK_PER_HOUR', 5),

    // Trình thông dịch Python cho python/metrics.py (F5.1). Image Docker cài sẵn python3 + scikit-learn.
    'python_bin' => env('KHDB_PYTHON_BIN', 'python3'),

    // N6: các hàng đợi worker xử lý (worker: default, maintenance; worker-batch: batch), hiện ở trang theo dõi hàng đợi.
    'queues' => ['default', 'batch', 'maintenance'],

    // F2.2 tải trực tiếp: Copernicus Marine Toolbox (venv /opt/copernicus trong image), GLORYS12V1 theo tháng, tầng mặt.
    // Tài khoản chỉ đọc từ biến môi trường, truyền vào tiến trình Python qua env, không ghi ra log/tệp.
    'copernicus' => [
        'username' => env('COPERNICUSMARINE_SERVICE_USERNAME'),
        'password' => env('COPERNICUSMARINE_SERVICE_PASSWORD'),
        'python_bin' => env('KHDB_COPERNICUS_PYTHON', '/opt/copernicus/bin/python'),
        'dataset_id' => env('KHDB_COPERNICUS_DATASET', 'cmems_mod_glo_phy_my_0.083deg_P1M-m'),
        'first_month' => '1993-01',
        'max_months' => 120,
        'timeout' => 720, // giây cho tiến trình tải; job DownloadCopernicusJob còn thời gian chuyển .nc → CSV (BUG-R1-18)
    ],

    // Mật khẩu tài khoản thử (DevAccountSeeder, chỉ chạy khi APP_ENV=local|testing).
    'seed' => [
        'admin' => env('SEED_ADMIN_PASSWORD'),
        'researcher' => env('SEED_RESEARCHER_PASSWORD'),
        'viewer' => env('SEED_VIEWER_PASSWORD'),
    ],
];
