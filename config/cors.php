<?php

// BUG-R3-19: chỉ trả CORS cho chính giao diện của hệ thống (thay cho '*' mặc định của Laravel).
// SPA gọi API cùng origin qua Nginx (Prod) hoặc proxy Vite (Dev), nên không cần mở cho origin khác.
$own = array_map(fn ($u) => rtrim((string) $u, '/'), [env('FRONTEND_URL'), env('APP_URL')]);

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_unique(array_filter($own))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
