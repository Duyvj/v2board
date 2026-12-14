<?php

// Deliberately outside public/. A demo must never read the operator's panel .env or DB.
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || getenv('NOI_DEMO') !== 'local-only') {
    exit(1);
}

$root = dirname(__DIR__, 2);
$state = $root . '/storage/noi-demo';
if (is_file($root . '/.env') || is_file($root . '/config/v2board.php')) {
    echo "Chỉ chạy bản thử trong thư mục riêng, không dùng thư mục V2Board thật.\n";
    exit(1);
}
foreach ([$state, $state . '/views', $state . '/data', $root . '/storage/logs', $root . '/bootstrap/cache'] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        echo "Không tạo được thư mục dữ liệu thử.\n";
        exit(1);
    }
}
if (!is_file($state . '/key')) file_put_contents($state . '/key', 'base64:' . base64_encode(random_bytes(32)), LOCK_EX);
if (!is_file($state . '/demo.sqlite')) touch($state . '/demo.sqlite');
$env = [
    'APP_ENV' => 'testing', 'APP_KEY' => trim(file_get_contents($state . '/key')),
    'APP_URL' => 'http://127.0.0.1:18086', 'APP_DEVICE_MODE' => 'true', 'APP_DEBUG' => 'false',
    'APP_CONFIG_CACHE' => 'storage/noi-demo/config.php', 'APP_ROUTES_CACHE' => 'storage/noi-demo/routes.php',
    'APP_SERVICES_CACHE' => 'storage/noi-demo/services.php', 'APP_PACKAGES_CACHE' => 'storage/noi-demo/packages.php',
    'APP_EVENTS_CACHE' => 'storage/noi-demo/events.php', 'VIEW_COMPILED_PATH' => $state . '/views',
    'CACHE_DRIVER' => 'file', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $state . '/demo.sqlite', 'MAIL_DRIVER' => 'array',
];
foreach ($env as $name => $value) {
    $_SERVER[$name] = $_ENV[$name] = $value;
    putenv($name . '=' . $value);
}

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::capture();
$app->instance('request', $request);
$kernel->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.url' => null,
    'database.connections.sqlite.database' => $state . '/demo.sqlite',
    'database.connections.sqlite.foreign_key_constraints' => true,
    'database.connections.sqlite.busy_timeout' => 5000,
    'cache.default' => 'file', 'cache.stores.file.path' => $state . '/data',
    'logging.default' => 'single', 'queue.default' => 'sync',
    'app.timezone' => 'Asia/Ho_Chi_Minh', 'app.device_mode' => true,
    'noi_demo' => true, 'app.device_sharing_alerts' => true,
    'v2board' => [
        'app_name' => 'V2Board', 'currency' => 'VND', 'currency_symbol' => '₫',
        'try_out_plan_id' => 0, 'email_verify' => 0, 'surplus_enable' => 0,
        'recaptcha_enable' => 0, 'stop_register' => 0,
    ],
]);
// Read the stock defaults without writing config files in the application.
$theme = json_decode(file_get_contents(public_path('theme/default/config.json')), true);
foreach ($theme['configs'] as $field) {
    config(['theme.default.' . $field['field_name'] => $field['default_value'] ?? '']);
}
