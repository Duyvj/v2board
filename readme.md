# Nối VPN · V2Board với giới hạn thiết bị

Bản fork của [wyx2685/v2board](https://github.com/wyx2685/v2board) bổ sung trang khách hàng tiếng Việt, API đăng nhập theo thiết bị và đồng bộ UUID riêng cho từng máy. Bảng quản trị V2Board gốc và chế độ tương thích vẫn được giữ lại. Ứng dụng Android được phát triển và phát hành riêng.

**[Hướng dẫn cài trên VPS](docs/CAI-DAT.md)** · **[API thiết bị](docs/ANDROID.md)** · [Thử trên Windows](tools/demo/DOC-TRUOC.txt)

![Trang đăng nhập Nối VPN](docs/previews/web-login.png)

## Quy tắc thiết bị

| Trường hợp | Kết quả |
| --- | --- |
| Chưa mua gói | Đăng nhập thành công trên 1 máy, hiện “Tài khoản chưa mua gói.” và khóa kết nối VPN. |
| Gói giới hạn N máy | Máy thứ N+1 bị chặn ngay khi đăng nhập. Các máy hợp lệ vẫn dùng được. |
| Đăng xuất rồi đăng nhập trên cùng máy | Giữ nguyên chỗ và UUID. |
| Gỡ máy trên web hoặc trong app | Hủy phiên của máy đó. Node thu hồi UUID khi đồng bộ. Lần liên kết tiếp theo cấp UUID mới. |
| Đăng nhập web | Không chiếm chỗ. Có thể mua gói và gỡ máy ngay cả khi đã đủ thiết bị. |

Android gửi `X-HWID`. Backend lưu dấu băm riêng theo tài khoản, cấp UUID khi liên kết và cộng lưu lượng từng thiết bị về đúng tài khoản. Đây là giới hạn số thiết bị được liên kết. X-HWID do client khai báo nên không chứng minh tuyệt đối danh tính phần cứng.

## Cài mới

Dùng Linux, PHP 8.2 trở lên, Composer 2, MySQL hoặc MariaDB với InnoDB, Redis và một cơ sở dữ liệu **trống**. Xem [các phần mở rộng PHP cần cài và cấu hình Nginx, Horizon, cron](docs/CAI-DAT.md).

```bash
git clone --branch master https://github.com/Duyvj/v2board.git
cd v2board
bash init.sh
```

Lưu URL quản trị và mật khẩu tạm thời hiện trên terminal. Đặt thư mục web ở `public/`. Cấu hình HTTPS, nhóm quyền, gói và node VPN của bạn trước khi kết nối từ điện thoại. Có thể [bật nút tải APK](docs/ANDROID.md) khi bạn đã có bản cài để chia sẻ.

**Đã có V2Board đang chạy?** Đọc [hướng dẫn nâng cấp](docs/CAI-DAT.md#nang-cap) trước khi đổi source. Giữ `APP_KEY` và cấu hình hiện tại. Bật chế độ thiết bị sẽ thay UUID tài khoản chung trên node bằng UUID các thiết bị đã liên kết. Người dùng cần đăng nhập app để kết nối.

![Tổng quan tài khoản và các máy đã liên kết](docs/previews/web-dashboard.png)

## Nguồn và giấy phép

Panel dựa trên [bản gốc tại commit 0b6b9ad](https://github.com/wyx2685/v2board/tree/0b6b9ad842ecee247ae102bb72c1d74d5dd103ff) và giữ [giấy phép của V2Board](LICENSE). Phông chữ [Be Vietnam Pro](public/noi/fonts/OFL.txt) và thư viện [QR Code Generator](public/noi/vendor/qrcode.js) được phục vụ tại chỗ.
