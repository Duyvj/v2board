# Cài Nối VPN trên VPS

Bản fork này dùng Laravel 12 và PHP **8.2 trở lên**. Ví dụ bên dưới dành cho Ubuntu 24.04, PHP 8.3, Nginx, MariaDB, Redis và Supervisor. Có thể dùng MySQL 8 với InnoDB. Nếu đang vận hành V2Board, chuyển thẳng tới [Nâng cấp](#nang-cap).

**Chưa có tên miền?** Có thể cài panel trước, nhấn Enter ở câu hỏi địa chỉ web rồi cấu hình HTTPS sau. Để thử ngay trên máy tính, dùng [gói Windows cục bộ](../tools/demo/DOC-TRUOC.txt). Để kết nối VPN qua Internet, bạn cần một địa chỉ HTTPS với chứng chỉ hợp lệ và một node VPN riêng.

## 1. Chuẩn bị máy chủ

Trên máy chủ mới, cài các gói sau hoặc dùng thành phần tương đương của panel quản lý máy chủ. Nếu máy đã chạy web, giữ nguyên dịch vụ hiện có và điều chỉnh đường dẫn PHP, socket và người dùng chạy web cho phù hợp.

```bash
sudo apt update
sudo apt install git unzip composer nginx mariadb-server redis-server supervisor cron \
  php8.3-cli php8.3-fpm php8.3-mysql php8.3-redis php8.3-mbstring php8.3-xml \
  php8.3-curl php8.3-zip php8.3-bcmath
php -v
composer --version
redis-cli ping
```

Dùng Composer 2. PHP CLI cần `pcntl` và `posix` cho Horizon. PHP CLI và FPM cần cùng phiên bản và các mô-đun `pdo_mysql`, `redis`, `mbstring`, `curl`, `fileinfo`, `openssl`, `dom`, `xml` và `sodium`. Redis cục bộ mặc định trả `PONG`. Bảo vệ cổng Redis và cơ sở dữ liệu khỏi truy cập công cộng.

Tạo **một cơ sở dữ liệu trống** và tài khoản chỉ có quyền trên cơ sở dữ liệu đó. Mở `sudo mariadb` rồi thay chuỗi mật khẩu ví dụ bằng mật khẩu riêng trước khi chạy.

```sql
CREATE DATABASE noi_panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'noi_panel'@'127.0.0.1' IDENTIFIED BY 'THAY_BANG_MAT_KHAU_RIENG';
GRANT ALL PRIVILEGES ON noi_panel.* TO 'noi_panel'@'127.0.0.1';
EXIT;
```

## 2. Cài mới

Chạy Git và Composer bằng tài khoản triển khai của bạn. Các lệnh dưới đây giả định tài khoản đó có quyền dùng `sudo` và nhóm web là `www-data`.

```bash
sudo install -d -o "$USER" -g www-data -m 0750 /var/www/noi-vpn
git clone --branch master https://github.com/Duyvj/v2board.git /var/www/noi-vpn
cd /var/www/noi-vpn
bash init.sh
```

Trình cài tự tạo `.env` và `APP_KEY`. **Không chép `.env.example` trước khi chạy**. Nhập lần lượt địa chỉ web, máy chủ DB `127.0.0.1`, cổng `3306`, tên DB và người dùng `noi_panel`, mật khẩu MySQL, cuối cùng là email quản trị viên. Nếu nhập sai, chương trình sẽ dừng trước khi ghi cấu hình khi không kết nối được hoặc DB đã có bảng.

Lưu riêng **đường dẫn quản trị, email và mật khẩu tạm** được in một lần. Nếu để trống tên miền, sau này thay `http://localhost` bằng tên miền thật và giữ nguyên đường dẫn phía sau dấu `/`. Đăng nhập web người dùng bằng tài khoản quản trị rồi đổi mật khẩu tại **Trung Tâm Kiểm Soát → Đổi mật khẩu**.

Kiểm tra `.env`, đặc biệt các dòng sau. Đặt lại `APP_URL` khi có tên miền. Khi Redis có mật khẩu, cổng hoặc máy chủ riêng, điền đúng các biến `REDIS_*`. Không thay `APP_KEY` sau khi đã có thiết bị.

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://vpn.example.org
APP_DEVICE_MODE=true
APP_DEVICE_SHARING_ALERTS=true
APP_TIMEZONE=Asia/Ho_Chi_Minh
CACHE_DRIVER=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

Cho phép FPM đọc `.env` và ghi các tệp V2Board cần để lưu cấu hình. Chỉ tạo tệp cấu hình rỗng nếu chưa có. Giữ mã nguồn thuộc tài khoản triển khai.

```bash
cd /var/www/noi-vpn
if [ ! -e config/v2board.php ]; then
  printf '<?php\nreturn [];\n' > config/v2board.php
fi
sudo chgrp www-data .env config/v2board.php
chmod 640 .env
chmod 660 config/v2board.php
sudo chgrp -R www-data storage bootstrap/cache config/theme
sudo chmod -R g+rwX storage bootstrap/cache config/theme
sudo find storage bootstrap/cache config/theme -type d -exec chmod g+s {} +
php artisan noi:devices
php artisan config:cache
composer check-platform-reqs --no-dev
```

Nếu tài khoản triển khai không thuộc nhóm `www-data`, hãy chạy các lệnh Artisan cần ghi cache bằng tài khoản dịch vụ sau khi đã cấp quyền. Thư mục mặc định của website phải là **`/var/www/noi-vpn/public`**. Không phục vụ thư mục gốc chứa `.env`.

## 3. Mở web qua HTTPS

Trỏ DNS tới VPS và cấp chứng chỉ TLS cho tên miền. Tệp [nginx-noi.conf](nginx-noi.conf) giả định đã có chứng chỉ. Thay `vpn.example.org`, đường dẫn chứng chỉ, thư mục web và socket PHP bằng giá trị của bạn. Ví dụ kích hoạt lần đầu trên Ubuntu khi dùng cấu trúc `sites-available`.

```bash
sudo cp docs/nginx-noi.conf /etc/nginx/sites-available/noi-vpn
sudoedit /etc/nginx/sites-available/noi-vpn
sudo ln -s /etc/nginx/sites-available/noi-vpn /etc/nginx/sites-enabled/noi-vpn
sudo nginx -t && sudo systemctl reload nginx
```

Nếu dùng aaPanel hoặc reverse proxy khác, đặt web root tại `public`, chuyển các URL không trùng tệp tới `index.php`, giữ tiêu đề `Authorization` và `X-HWID`, không cache API. Tránh ghi query chứa token node vào access log. Trang khách hàng nằm ở `/`. Trang quản trị V2Board dùng đường dẫn riêng đã lưu ở bước 2.

Trang khách hàng dùng theme `default` gốc của V2Board. Trong chế độ thiết bị, theme chọn bản dịch tiếng Việt cho lần mở đầu tiên và giữ ngôn ngữ người dùng đã chọn. Trang khách chỉ hiển thị số máy đã liên kết. Việc tra cứu, cảnh báo và gỡ máy nằm trong SPA quản trị, ở mục **用户管理 → Quản lý thiết bị**. Nếu đang dùng theme khác, chọn lại `default` để có lối tắt tải APK. Giữ `APP_DEVICE_MODE=true` để app tiếp tục hoạt động.

## 4. Khởi động hàng đợi và lịch tác vụ

Horizon xử lý đơn hàng, gửi email và nhận báo cáo dung lượng. Cron ghi lưu lượng từ Redis về tài khoản và chạy những công việc định kỳ. Dùng đúng phiên bản PHP CLI của bước 1.

```bash
sudo cp docs/noi-horizon.conf /etc/supervisor/conf.d/noi-horizon.conf
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status noi-horizon
php artisan horizon:status
php artisan horizon:supervisors
```

Mở `sudo crontab -u www-data -e` và thêm đúng một dòng, giữ các công việc khác đang có.

```cron
* * * * * cd /var/www/noi-vpn && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Kiểm tra `php artisan schedule:list`. Nếu đã dùng một tiến trình Horizon hoặc cron cho cùng panel, cập nhật cấu hình hiện tại và tránh chạy trùng. Tham khảo [tài liệu Horizon](https://laravel.com/docs/12.x/horizon) và [lập lịch Laravel](https://laravel.com/docs/12.x/scheduling).

## 5. Tạo gói, node và thử APK

Bảng quản trị gốc giữ giao diện tiếng Trung. Các mục thường dùng gồm

| Mục quản trị | Cần làm |
| --- | --- |
| `系统配置` · Cấu hình | Đặt tên Nối VPN, URL HTTPS đúng với app, tiền tệ VND, mật khẩu giao tiếp node `server_token` ngẫu nhiên và riêng tư. Nếu muốn tài khoản mới luôn bắt đầu từ “Chưa mua gói”, tắt gói dùng thử tự động. |
| `权限组管理` · Nhóm quyền | Tạo một nhóm dùng chung cho gói và node. |
| `订阅管理` · Gói cước | Chọn nhóm, dung lượng và kỳ hạn. Đặt `device_limit` là số máy, ví dụ 2. Bật hiển thị gói. Chỉ dùng gói 0 ₫ trên môi trường thử. |
| `节点管理` · Node | Tạo node đang chạy, gán đúng nhóm, bật hiển thị và lưu ID node. Chọn giao thức phù hợp với ứng dụng. |
| `用户管理` · Tài khoản | Kiểm tra gói, hạn sử dụng, dung lượng và giới hạn của người dùng. Khi sửa gói, chọn cập nhật người dùng hiện tại nếu cần áp dụng ngay. |
| `支付配置` · Thanh toán | Khai báo cổng thanh toán và kiểm tra callback bằng môi trường thử của nhà cung cấp trước khi thu tiền thật. |

Panel quản lý tài khoản và cấp cấu hình. Trên máy chủ VPN, dùng backend tương thích UniProxy như [V2bX của wyx2685](https://github.com/wyx2685/V2bX) hoặc [v2node](https://github.com/wyx2685/v2node). Trỏ backend tới URL panel, dùng đúng token, loại node và ID đã lưu. Để node đồng bộ danh sách người dùng thường xuyên. Bản gốc mặc định dùng chu kỳ kéo và đẩy 60 giây. Node phải giữ nguyên số ID thiết bị trong báo cáo và xử lý việc xóa UUID khi đồng bộ.

1. Cài APK được cung cấp riêng. Để hiện nút **Tải app Android** trên web, [cấu hình đường dẫn tải](ANDROID.md). Nhập URL HTTPS gốc của panel trong app. **Không nhập URL GitHub, URL quản trị hoặc token node**.
2. Đăng ký tài khoản chưa mua gói. Máy đầu nhận thông báo chưa mua gói, máy thứ hai bị từ chối. Đăng nhập web vẫn được.
3. Kích hoạt gói 2 máy. Làm mới trên Android, đăng nhập thêm máy thứ hai. Thử máy thứ ba để xác nhận bị chặn.
4. Chờ một chu kỳ đồng bộ nếu máy vừa được liên kết lần đầu. Chọn node, cấp quyền VPN trên Android, thử một trang web và kiểm tra dung lượng sau khi cron chạy.
5. Quản trị viên mở **đường dẫn quản trị riêng** đã lưu ở bước 2, vào **用户管理 → Quản lý thiết bị**, tìm theo email rồi gỡ riêng máy cần hỗ trợ. Khách liên hệ quản trị viên khi cần đổi máy.

Khi chưa có gói, hạn mức luôn là **1**. Khi có gói, ưu tiên `v2_user.device_limit` rồi đến `v2_plan.device_limit`. Giá trị 0 hoặc cả hai để trống cho phép không giới hạn. Giảm gói giữ thứ tự máy đã liên kết, đánh dấu máy vượt giới hạn và ngừng cấp quyền VPN cho các máy đó. Đăng xuất không giải phóng chỗ. Gỡ máy sẽ thu hồi phiên ngay trên panel. Hiệu lực trên node phụ thuộc vào chu kỳ đồng bộ và cách backend xử lý kết nối đang mở.

<a id="canh-bao-uuid"></a>
## 6. Theo dõi dấu hiệu dùng chung UUID

Tính năng bật mặc định trong chế độ thiết bị. Trong **trang quản trị**, đăng nhập bằng tài khoản quản trị và mở **Quản lý thiết bị**. Nếu có cảnh báo, **Trang Chủ** cũng có đường dẫn tới danh sách. Mỗi mục cho biết email, tên và mã thiết bị, số IP, thời gian cùng hoạt động, node và lần gần nhất. Chọn **Xem tài khoản** để đối chiếu máy trước khi quyết định.

- Panel đối chiếu từng UUID qua ID liên kết mà node đã nhận. Hai máy đăng ký hợp lệ trên một tài khoản có hai UUID riêng. Một IP xuất hiện ở nhiều node vẫn chỉ tính một lần.
- Cần ít nhất 2 IP cùng hoạt động trong **tối thiểu 120 giây**, mỗi IP xuất hiện qua **ít nhất 3 báo cáo khác thời điểm**. Lịch chạy mỗi phút ở bước 4 xử lý nền. Lúc cảnh báo xuất hiện phụ thuộc vào chu kỳ gửi báo cáo và lượt chạy kế tiếp. App không phải gửi thêm yêu cầu khi đăng nhập hoặc kết nối.
- **Đang ghi nhận** cho biết có báo cáo gần đây còn đáp ứng điều kiện. Khi báo cáo mới chỉ còn một IP hoặc dữ liệu quá cũ, mục này chuyển thành **Đã ghi nhận**. Bộ nhớ đệm giữ tối đa 500 cảnh báo, một mục mỗi liên kết, trong 24 giờ kể từ lần ghi nhận cuối. Xóa cache sẽ mất lịch sử này.
- Đây là dấu hiệu cần kiểm tra. Nhiều máy sau cùng một IP công cộng, dùng luân phiên hoặc quá ít lưu lượng có thể không tạo cảnh báo. Một điện thoại dùng đồng thời Wi-Fi và mạng di động hoặc IPv4 và IPv6 có thể tạo cảnh báo. Hệ thống **không tự khóa**, không đặt thêm giới hạn IP.
- Khi xác nhận cần thu hồi, chọn **Gỡ thiết bị** và kiểm tra email cùng mã máy trong hộp xác nhận. UUID của liên kết đó và mọi bản sao sẽ mất quyền sau khi node đồng bộ. Việc này không gỡ các UUID khác của tài khoản. Máy hợp lệ đăng nhập lại sẽ được cấp UUID mới.

### Kiểm tra khi chưa thấy dữ liệu

Trang cảnh báo hiển thị lần kiểm tra, số node báo cáo và số thiết bị quan sát được. Nếu chưa có lượt kiểm tra, kiểm tra cron ở bước 4. Có thể chạy một lượt thủ công trong thư mục panel.

```bash
php artisan schedule:list
php artisan noi:device-alerts
```

Nếu có lịch chạy nhưng chưa có dữ liệu, thử tạo lưu lượng trên một thiết bị đã mua gói. Node phải gửi IP nguồn theo đúng ID thiết bị tới `POST /api/v1/server/UniProxy/alive`. Chỉ báo cáo tổng dung lượng qua `push` sẽ không đủ. [V2bX](https://github.com/wyx2685/V2bX/blob/master/node/user.go) và [v2node](https://github.com/wyx2685/v2node/blob/master/node/user.go) có thể bỏ qua máy có ít lưu lượng. Không cần cài lại APK hay thêm bảng dữ liệu để bật cảnh báo trên bản Nối VPN đã cài giới hạn thiết bị.

Đặt `APP_DEVICE_SHARING_ALERTS=false` trong `.env` rồi chạy `php artisan config:cache` nếu muốn tắt. Việc này dừng thu thập cho mục cảnh báo và ẩn kết quả, vẫn giữ giới hạn số thiết bị đăng nhập. Các mục cũ trong bộ nhớ đệm sẽ tự hết hạn.

<a id="nang-cap"></a>
## Nâng cấp từ wyx2685/v2board

Áp dụng cho cấu trúc DB của [bản gốc 0b6b9ad](https://github.com/wyx2685/v2board/tree/0b6b9ad842ecee247ae102bb72c1d74d5dd103ff) có `device_limit` trên `v2_user` và `v2_plan`. Với bản tùy biến khác, thử trên bản sao dữ liệu trước.

1. Sao lưu DB, `.env`, `config/v2board.php`, theme, các tệp luật và tài nguyên riêng. Ghi lại URL quản trị, bản code hiện tại và cấu hình node. Chọn thời gian bảo trì, ngừng tiếp nhận thay đổi và để các báo cáo lưu lượng cũ được ghi hết trước khi đổi.
2. Clone fork vào thư mục mới. Chép cấu hình đã sao lưu sang, giữ nguyên `APP_KEY`, thông tin DB, tiền tệ và các tiền tố Redis. Đặt `APP_DEVICE_MODE=false` trong khi chuẩn bị. Không chạy `init.sh`, `v2board:install`, `key:generate` hay nhập `database/install.sql` trên DB cũ.
3. Cài thư viện và thêm bảng thiết bị bằng các lệnh sau. `noi:devices` kiểm tra cấu trúc sẵn có, chỉ thêm bảng thiết bị và có thể chạy lại. Không cần áp dụng toàn bộ lịch sử `database/update.sql`.

```bash
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan config:clear
php artisan noi:devices
php artisan view:clear
```

4. Áp dụng quyền tệp như bước 2. Đặt `APP_DEVICE_MODE=true`, chạy `php artisan config:cache`, đổi web root, cron và Supervisor sang bản mới. Khởi động lại Horizon và đồng bộ toàn bộ node. Khi chế độ này bật, link thuê bao cũ dùng token tài khoản và UUID chung không còn cấp VPN. **Khách cần đăng nhập trên app để liên kết từng máy**.
5. Kiểm tra một tài khoản mẫu, thử gỡ thiết bị và kiểm tra báo cáo dung lượng trước khi mở lại cho khách hàng.

**Quay lại chế độ cũ** nếu cần bằng cách dừng đồng bộ trong khi chuyển, đặt `APP_DEVICE_MODE=false`, chạy `php artisan config:clear`, `php artisan config:cache`, `php artisan horizon:terminate` và buộc các node nạp lại toàn bộ danh sách. Chế độ cũ dùng lại giao diện, token thuê bao và UUID tài khoản gốc, nên các liên kết cũ có thể hoạt động lại. Bảng thiết bị vẫn được giữ. Khi cần quay lại toàn bộ phần mềm cũ, dùng bản sao đã sao lưu tương ứng.

**Cập nhật các phiên bản Nối VPN sau này** bằng `bash update.sh` trên nhánh `master` sau khi sao lưu, kiểm tra thay đổi và xác nhận `origin` trỏ đúng fork. Script dùng `git pull --ff-only` và `composer install` với lockfile, giữ thay đổi cục bộ. Chỉ dùng script của fork này.

## Khi gặp lỗi

- **App báo sai địa chỉ** — thử mở chính địa chỉ HTTPS đó bằng trình duyệt trên điện thoại. Tránh chuyển hướng, đường dẫn con, chứng chỉ tự ký và proxy làm mất tiêu đề.
- **Gói đã thanh toán nhưng chưa kích hoạt** — kiểm tra `php artisan horizon:status`, `php artisan queue:failed`, Supervisor, Redis và callback thanh toán. Lịch sử đơn hàng có nút kiểm tra trạng thái.
- **Chưa có máy chủ** — kiểm tra gói còn hạn, lưu lượng còn đủ, node hiển thị, nhóm quyền trùng và cấu hình node tương thích. Nếu node vừa nạp lại, chờ lần đồng bộ tới.
- **Quá thiết bị sau khi đổi điện thoại hoặc đổi khóa ký APK** — gỡ mục cũ trên web và đăng nhập lại. Giữ nguyên `APP_KEY` qua mọi lần cập nhật. Không dùng chức năng đặt lại toàn bộ thông tin bảo mật nếu chỉ muốn gỡ một máy.
- **Thiếu nút tải app** — kiểm tra `android_download_url` hoặc tệp `public/clients/noi-vpn.apk`. [Hướng dẫn tích hợp ứng dụng](ANDROID.md) mô tả cách cấu hình và giới hạn của X-HWID.
