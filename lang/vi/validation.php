<?php

// Thông báo kiểm tra đầu vào tiếng Việt (mục 10.5) cho các quy tắc đang dùng.
return [
    'accepted' => ':attribute phải được chấp nhận.',
    'between' => ['numeric' => ':attribute phải nằm trong khoảng :min đến :max.'],
    'boolean' => ':attribute phải là đúng hoặc sai.',
    'confirmed' => 'Xác nhận :attribute không khớp.',
    'different' => ':attribute phải khác :other.',
    'email' => ':attribute không đúng định dạng email.',
    'file' => ':attribute phải là một tệp.',
    'in' => ':attribute không hợp lệ.',
    'integer' => ':attribute phải là số nguyên.',
    'max' => ['file' => ':attribute không được lớn hơn :max KB.', 'string' => ':attribute không được dài quá :max ký tự.', 'numeric' => ':attribute không được lớn hơn :max.'],
    'mimes' => ':attribute phải là tệp loại: :values.',
    'mimetypes' => ':attribute phải là tệp loại: :values.',
    'min' => ['string' => ':attribute phải có ít nhất :min ký tự.', 'numeric' => ':attribute phải từ :min trở lên.'],
    'numeric' => ':attribute phải là số.',
    'password' => ['min' => ':attribute phải có ít nhất :min ký tự.'],
    'regex' => ':attribute không đúng định dạng.',
    'required' => 'Vui lòng nhập :attribute.',
    'string' => ':attribute phải là chuỗi ký tự.',
    'unique' => ':attribute đã được dùng.',
    'uploaded' => 'Tải :attribute lên không thành công (có thể quá dung lượng).',
    'attributes' => [
        'email' => 'email', 'password' => 'mật khẩu', 'current_password' => 'mật khẩu hiện tại', 'name' => 'tên',
        'role' => 'vai trò', 'lat_min' => 'vĩ độ min', 'lat_max' => 'vĩ độ max', 'lon_min' => 'kinh độ min', 'lon_max' => 'kinh độ max',
        'file' => 'tệp', 'month' => 'tháng', 'code' => 'mã phiên bản', 'connectivity' => 'kiểu lân cận', 'h' => 'bán kính h',
        'upload_id' => 'mã tải lên', 'on_duplicate' => 'cách xử lý trùng',
    ],
];
