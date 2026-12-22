# Tích hợp ứng dụng với V2Board

[Hướng dẫn cài panel](CAI-DAT.md) · [Bộ thử Windows](../tools/demo/DOC-TRUOC.txt)

Kho này cung cấp web và API. Ứng dụng Android và APK được quản lý riêng. Trên app, nhập URL gốc của panel như `https://vpn.example.org`. Cần chứng chỉ HTTPS hợp lệ, không chuyển hướng tới tên miền khác và giữ nguyên các tiêu đề `Authorization` và `X-HWID` khi dùng reverse proxy.

## Bật nút tải ứng dụng

Nút **Tải app Android** nằm trong các lối tắt ở **Trang Chủ** của giao diện mặc định V2Board. Nút này ẩn khi chưa có bản cài. Khi muốn cung cấp APK cho người truy cập web, chọn một trong hai cách sau.

1. Trong quản trị V2Board, đặt `android_download_url` thành địa chỉ HTTPS trực tiếp của tệp APK. URL phải dùng được trên điện thoại và không yêu cầu quyền vào kho mã nguồn.
2. Tạo thư mục `public/clients` và chép bản APK bạn muốn phát hành vào `public/clients/noi-vpn.apk`. Cấp quyền đọc tệp cho Nginx. Để trống `android_download_url` để web tự nhận tệp này. Git bỏ qua APK khi cập nhật.

Nếu muốn thử trong nhóm riêng, chuyển APK trực tiếp cho người thử và giữ cả hai mục trống. Chỉ dùng bản đã ký với khóa phát hành của bạn khi phân phối chính thức.

## Liên kết từ ứng dụng

Giao diện `default` xử lý các liên kết của APK hiện tại. `#/plans` mở trang mua gói `#/plan`, kể cả khi app gửi liên kết đăng nhập một lần. `#/forgot` mở `#/forgetpassword`. `#/devices` chuyển về hỗ trợ vì việc gỡ máy chỉ dành cho quản trị viên. Đăng ký dùng trang `#/register` của V2Board.

## X-HWID và UUID

Mỗi thiết bị gửi một mã ổn định ở tiêu đề `X-HWID`. Mã dài 1 đến 255 ký tự ASCII in được, phân biệt hoa thường, không có dấu cách hay dấu phẩy. Mã không nên chứa thông tin nhận dạng cá nhân. Máy chủ kết hợp mã và ID tài khoản qua HMAC-SHA256 với `APP_KEY` và chỉ lưu dấu băm. Khi liên kết máy, máy chủ tạo UUIDv5 từ dấu băm với namespace ngẫu nhiên. Đăng nhập lại trên cùng máy giữ nguyên UUID cho tới khi gỡ.

Hạn mức áp dụng cho số máy đã liên kết. Tài khoản chưa mua gói được đăng nhập trên một máy và không nhận UUID sử dụng VPN. Phiên web không chiếm chỗ và không lấy được cấu hình VPN. Cơ chế này dựa trên mã do ứng dụng gửi. Nếu nghi ngờ UUID bị sao chép, hãy gỡ thiết bị và đợi node đồng bộ. Đổi khóa ký app hoặc đặt lại điện thoại có thể làm thay đổi mã máy.

## Cảnh báo cho quản trị viên

[Cảnh báo dùng chung UUID](CAI-DAT.md#canh-bao-uuid) chạy trên panel. Không cần sửa app, gửi nhịp báo từ điện thoại hay kiểm tra IP trước mỗi kết nối. Node gửi báo cáo UniProxy `alive` dạng `{"1000000000":["192.0.2.15","198.51.100.31"]}` với khóa là ID liên kết thiết bị do panel cấp. Số cổng và hậu tố node được loại bỏ khi đối chiếu IP. Bộ nhớ đệm riêng của tính năng dùng dấu băm HMAC theo từng liên kết để so sánh IP. Cơ chế thống kê IP trực tuyến sẵn có của V2Board vẫn hoạt động như trước.

Chỉ quản trị viên được gọi `GET /api/v1/<đường-dẫn-quản-trị>/user/deviceAlerts?page=1`. Kết quả trả tối đa 10 mục mỗi trang, không trả UUID, X-HWID hay địa chỉ IP nguồn. API này không cần thiết cho ứng dụng Android.

## Xóa tài khoản

Khách tự xóa tài khoản trong app ở **Tài khoản** → **Xóa tài khoản**, hoặc tại trang công khai `https://<tên-miền>/delete-account` khi không còn cài app. Cả hai cách đều yêu cầu mật khẩu và dùng chung giới hạn nhập sai với đăng nhập. Dùng địa chỉ trang này cho mục xóa tài khoản trong Google Play Console.

Thao tác có hiệu lực ngay và không khôi phục được. Panel xóa email, mật khẩu, thiết bị, phiên đăng nhập, gói, số dư, lịch sử lưu lượng, yêu cầu hỗ trợ, mã mời và nhật ký email. Đơn hàng và hoa hồng được giữ để đối soát với `user_id = 0`, đơn chưa thanh toán chuyển sang đã hủy. Node ngừng nhận UUID ở lần đồng bộ kế tiếp. Nếu bật gói dùng thử, panel giữ mã băm của email trong bộ nhớ đệm 180 ngày để một email không nhận dùng thử nhiều lần.

Tài khoản quản trị, nhân viên và tài khoản bị khóa không tự xóa được. Khi có đơn đã thanh toán đang xử lý, API trả 409 `ORDER_PROCESSING`.

## API chính

Các đường dẫn dưới đây dùng tiền tố `/api/v1`. App gửi `Accept: application/json`, `Content-Language: vi-VN` và `X-HWID`. Sau khi đăng nhập, thêm `Authorization: Bearer <auth_data>` trên mọi yêu cầu. Không đưa mã phiên vào URL.

| Phương thức và đường dẫn | Dữ liệu và phản hồi |
| --- | --- |
| `POST /app/login` | JSON gồm `email`, `password`, `device_name` tùy chọn. Trả `data.auth_data`, `device_id`, `device_limit`, `device_count`, `plan_status`, `can_connect` và `uuid`. |
| `POST /app/register` | Cùng điều kiện tạo tài khoản với web. Mã mời, CAPTCHA hoặc mã email tùy cấu hình panel. App lấy các điều kiện này từ `GET /guest/comm/config` và mở trang web khi có CAPTCHA. |
| `GET /user/getSubscribe` | Tải lại gói, hạn, lưu lượng và trạng thái thiết bị sau khi thanh toán hoặc đổi gói. |
| `GET /app/nodes` | Danh sách node được phép và cấu hình outbound của máy đang đăng nhập. |
| `POST /user/logout` | Thoát phiên hiện tại, giữ liên kết. |
| `POST /user/deleteAccount` | JSON gồm `password`. Xóa vĩnh viễn tài khoản đang đăng nhập. |
| `POST /user/getQuickLoginUrl` | Với `{"redirect":"plans"}`, tạo liên kết một lần có hiệu lực tối đa 60 giây để mở web. |

Quản trị viên dùng đường dẫn quản trị riêng, mở **用户管理 → Quản lý thiết bị** để tra cứu email, xem các máy và gỡ một máy. Khách không có API xem, đổi tên hoặc gỡ máy. Những endpoint cũ `/user/devices`, `/user/devices/remove` và `/user/resetSecurity` trả `DEVICE_ADMIN_REQUIRED` trong chế độ thiết bị.

Chưa mua gói vẫn trả HTTP 200 và `NO_PLAN`. Gói hết hạn trả `PLAN_EXPIRED`, hết dung lượng trả `TRAFFIC_EXHAUSTED`. Cả ba trạng thái đều có `can_connect=false` và `uuid=null`. Quá giới hạn trả HTTP 403 với `DEVICE_LIMIT_EXCEEDED` ngay lúc đăng nhập, không cấp phiên. Thiếu hay sai định dạng mã máy trả 422 `INVALID_HWID`. Phiên sai máy trả 403 `DEVICE_MISMATCH`. Phiên đã hủy trả 401.
