<?php

return [
    // Cấp token Bearer qua POST /api/v1/auth/token cho Swagger/công cụ. Chỉ bật ở dev; prod để false.
    'dev_tokens' => (bool) env('KHDB_DEV_TOKENS', false) && env('APP_ENV') !== 'production',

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
        'timeout' => 900,
    ],

    // Mật khẩu tài khoản thử (DevAccountSeeder, chỉ chạy khi APP_ENV=local|testing).
    'seed' => [
        'admin' => env('SEED_ADMIN_PASSWORD'),
        'researcher' => env('SEED_RESEARCHER_PASSWORD'),
        'viewer' => env('SEED_VIEWER_PASSWORD'),
    ],
];
