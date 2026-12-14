<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class NoiDevices extends Command
{
    protected $signature = 'noi:devices';
    protected $description = 'Bổ sung bảng thiết bị cho bản wyx2685/v2board đang dùng';

    public function handle(): int
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || !Schema::hasColumns('v2_user', ['id', 'uuid', 'plan_id', 'device_limit'])
            || !Schema::hasColumns('v2_plan', ['id', 'device_limit'])) {
            $this->error('Cần cơ sở dữ liệu wyx2685/v2board có sẵn device_limit trên cả v2_user và v2_plan.');
            return self::FAILURE;
        }

        DB::unprepared(file_get_contents(database_path('device.sql')));
        if (!Schema::hasColumns('v2_user_device', [
            'id', 'user_id', 'slot', 'name', 'hwid_hash', 'uuid', 'created_at', 'updated_at',
        ]) || !Schema::hasIndex('v2_user_device', ['user_id', 'slot'], 'unique')
            || !Schema::hasIndex('v2_user_device', ['user_id', 'hwid_hash'], 'unique')
            || !Schema::hasIndex('v2_user_device', ['uuid'], 'unique')) {
            $this->error('Bảng v2_user_device có cấu trúc khác. Hãy đối chiếu với database/device.sql trước khi bật app.');
            return self::FAILURE;
        }
        $this->info('Bảng thiết bị đã sẵn sàng. Dữ liệu tài khoản và các thiết bị đã liên kết được giữ nguyên.');
        return self::SUCCESS;
    }
}
