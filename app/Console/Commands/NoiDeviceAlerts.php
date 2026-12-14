<?php

namespace App\Console\Commands;

use App\Services\DeviceSharingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class NoiDeviceAlerts extends Command
{
    protected $signature = 'noi:device-alerts';
    protected $description = 'Kiểm tra dấu hiệu một UUID hoạt động từ nhiều IP trên các node';

    public function handle(DeviceSharingService $service): int
    {
        if (!config('app.device_mode') || !config('app.device_sharing_alerts')) {
            $this->info('Tính năng cảnh báo đang tắt.');
            return self::SUCCESS;
        }
        $count = Cache::lock('noi:sharing:v1:scan', 300)->get(fn() => $service->scan());
        $this->info($count === false ? 'Đang có lượt kiểm tra khác.' : "Số UUID có dấu hiệu dùng chung trong lượt này: {$count}");
        return self::SUCCESS;
    }
}
