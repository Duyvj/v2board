<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Utils\Helper;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class V2boardInstall extends Command
{
    protected $signature = 'v2board:install';
    protected $description = 'Cài Nối VPN trên một cơ sở dữ liệu MySQL hoặc MariaDB trống';

    public function handle(): int
    {
        $path = app()->environmentFilePath();
        if (file_exists($path) || is_link($path) || is_file(config_path('v2board.php'))) {
            $this->error('Đã có cấu hình. Để nâng cấp V2Board, hãy sao lưu rồi chạy php artisan noi:devices.');
            return self::FAILURE;
        }
        if (app()->configurationIsCached()) {
            $this->error('Trước khi cài, hãy chạy php artisan config:clear.');
            return self::FAILURE;
        }
        $this->info('Nối VPN · Cài mới V2Board');
        $url = rtrim((string)$this->ask('Địa chỉ web HTTPS (Enter nếu chưa có tên miền)', 'http://localhost'), '/');
        $host = (string)$this->ask('Máy chủ MySQL', '127.0.0.1');
        $port = (string)$this->ask('Cổng MySQL', '3306');
        $database = (string)$this->ask('Tên cơ sở dữ liệu trống đã tạo');
        $username = (string)$this->ask('Tên người dùng MySQL');
        $password = (string)$this->secret('Mật khẩu MySQL');
        $email = (string)$this->ask('Email quản trị viên');
        if ($url !== 'http://localhost' && (!filter_var($url, FILTER_VALIDATE_URL)
            || !preg_match('~\Ahttps://[^/?#@]+\z~i', $url))) {
            $this->error('Hãy nhập địa chỉ dạng https://vpn.example.org hoặc nhấn Enter.');
            return self::FAILURE;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 64
            || !ctype_digit($port) || (int)$port < 1 || (int)$port > 65535
            || !preg_match('/\A[A-Za-z0-9_.:-]+\z/', $host)
            || !preg_match('/\A[A-Za-z0-9_-]+\z/', $database) || $username === '') {
            $this->error('Kiểm tra tên máy chủ, cổng, cơ sở dữ liệu, người dùng và email.');
            return self::FAILURE;
        }

        // Artisan has already booted. Changing .env alone would leave the old
        // connection active for the entire import.
        config(['database.default' => 'mysql', 'database.connections.mysql' => array_replace(
            config('database.connections.mysql'), compact('host', 'port', 'database', 'username', 'password'),
            ['url' => null, 'unix_socket' => '']
        )]);
        DB::purge('mysql');
        try {
            if (DB::select('SHOW TABLES')) {
                $this->error('Cơ sở dữ liệu có sẵn bảng. Đã dừng trước khi ghi dữ liệu hoặc tạo .env.');
                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            $this->error('Không thể kết nối MySQL. Kiểm tra thông tin đăng nhập, quyền và phần mở rộng pdo_mysql.');
            return self::FAILURE;
        }

        $key = 'base64:' . base64_encode(Encrypter::generateKey('AES-256-CBC'));
        $sql = file_get_contents(database_path('install.sql'));
        if (!$sql || preg_match('/^\s*(?:DROP|TRUNCATE|DELETE)\b/im', $sql)) {
            $this->error('Tệp database/install.sql bị thiếu hoặc có lệnh xóa dữ liệu.');
            return self::FAILURE;
        }
        $env = file_get_contents(base_path('.env.example'));
        foreach (['APP_KEY' => $key, 'APP_URL' => $url, 'DB_HOST' => $host, 'DB_PORT' => $port,
            'DB_DATABASE' => $database, 'DB_USERNAME' => $username, 'DB_PASSWORD' => $password] as $field => $value) {
            if (strpbrk($value, "\r\n\0") !== false) {
                $this->error("Giá trị {$field} chứa ký tự không hợp lệ.");
                return self::FAILURE;
            }
            $line = $field . '="' . addcslashes($value, "\\\"\$") . '"';
            $env = preg_replace_callback("/^{$field}=[^\r\n]*/m", static fn() => $line, $env, 1, $count);
            if ($count !== 1) {
                $this->error("Thiếu {$field} trong .env.example.");
                return self::FAILURE;
            }
        }
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$file) {
            $this->error('Không thể tạo .env mới. Kiểm tra quyền ghi và tệp có sẵn.');
            return self::FAILURE;
        }
        $written = fwrite($file, $env);
        fclose($file);
        if ($written !== strlen($env)) {
            $this->error('Ghi .env chưa hoàn tất. Hãy kiểm tra dung lượng đĩa.');
            return self::FAILURE;
        }

        $adminPassword = Str::random(24);
        try {
            foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) as $statement) {
                if (trim(preg_replace('/^--.*$/m', '', $statement)) !== '') {
                    DB::unprepared($statement);
                }
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            User::create([
                'email' => $email, 'password' => password_hash($adminPassword, PASSWORD_DEFAULT),
                'uuid' => Helper::guid(true), 'token' => Helper::guid(), 'is_admin' => 1,
            ]);
        } catch (\Throwable $e) {
            $this->error('Cài chưa hoàn tất. Giữ lại .env và kiểm tra quyền tạo bảng, phiên bản MySQL và các bảng vừa tạo.');
            $this->error('Mã lỗi ' . $e->getCode());
            return self::FAILURE;
        }
        $this->info('Đã cài Nối VPN. Hãy lưu riêng thông tin dưới đây và đổi mật khẩu sau lần đăng nhập đầu tiên.');
        $this->line($url . '/' . hash('crc32b', $key));
        $this->line('Email quản trị viên    ' . $email);
        $this->line('Mật khẩu tạm thời     ' . $adminPassword);
        $this->info('Tiếp theo, kiểm tra Redis, cấu hình web, Horizon và cron theo docs/CAI-DAT.md.');
        return self::SUCCESS;
    }
}
