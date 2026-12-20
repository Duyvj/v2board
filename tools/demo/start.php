<?php

if (PHP_SAPI !== 'cli' || getenv('NOI_DEMO') !== 'local-only') exit(1);
foreach (['pdo_sqlite', 'mbstring', 'openssl', 'curl', 'fileinfo', 'sodium'] as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(STDERR, "Thiếu phần mở rộng PHP {$extension}.\n");
        exit(1);
    }
}
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/seed.php';
echo <<<'HELP'

    NỐI VPN  /  BẢN THỬ TRÊN WINDOWS

    Mở trình duyệt tại http://127.0.0.1:18086
    Quản lý thiết bị tại http://127.0.0.1:18086/admin
    Chỉ dùng tài khoản thử. Mật khẩu chung là NoiVPN-2026

    moi@example.org     Chưa mua gói, được liên kết 1 máy
    day@example.org     Đã đủ 1 máy, nhờ quản trị viên gỡ máy mẫu
    thu@example.org     Đã có gói 3 máy
    quantri@example.org Quản trị viên, xem cảnh báo dùng chung UUID mô phỏng

    Dùng Ctrl+C để dừng. Xem DOC-TRUOC.txt để thử trên Android.
    Bản thử không gửi email, thu tiền hoặc chuyển tiếp lưu lượng VPN.


HELP;
