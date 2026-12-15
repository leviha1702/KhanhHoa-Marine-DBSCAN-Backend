<?php

/*
| Ma trận quyền theo mục 7 tài liệu nghiệp vụ (khóa resource.action → vai trò được phép).
| AppServiceProvider đăng ký mỗi khóa thành một Gate; route dùng middleware can:<khóa>.
| viewer (Người xem có tài khoản) không có quyền nội bộ nào: chỉ xem trang công khai và đổi mật khẩu.
*/
return [
    'users.manage' => ['admin'],          // F1.4, F1.5
    'regions.read' => ['researcher', 'admin'],
    'regions.write' => ['admin'],         // F2.1
    'datasets.read' => ['researcher', 'admin'],
    'datasets.write' => ['admin'],        // F2.3, F2.4, F2.6
    'datasets.stats' => ['researcher', 'admin'], // F2.5
    'networks.read' => ['researcher', 'admin'],  // F3.4
    'networks.write' => ['admin'],        // F3.1-F3.3
    'runs.read' => ['researcher', 'admin'],  // F4.7 xem lịch sử (admin xem để công bố F4.8)
    'runs.write' => ['researcher'],       // F4.1, F4.3-F4.5 chạy, F4.6 lô, F4.7 xóa
    'runs.publish' => ['admin'],          // F4.8
    'notifications.read' => ['researcher', 'admin'], // F1.10
    'comparison.read' => ['researcher', 'admin'], // F5.2, F5.3 (người xem dùng bản công bố ở /public)
    'stability.read' => ['researcher'],    // F5.4
    'reports.write' => ['researcher'],     // F5.5
    'feedbacks.manage' => ['admin'],       // F1.9 (gửi phản hồi F1.8 không cần đăng nhập)
    'queues.read' => ['admin'],            // N6 theo dõi hàng đợi
];
