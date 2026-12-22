<?php

// Only serve the assets and portal APIs required by the demo over loopback.
if (PHP_SAPI !== 'cli-server' || getenv('NOI_DEMO') !== 'local-only') exit(1);
$host = $_SERVER['HTTP_HOST'] ?? '';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (!in_array($host, ['127.0.0.1:18086', 'localhost:18086', '10.0.2.2:18086'], true)
    || ($origin !== '' && $origin !== 'http://' . $host)) {
    http_response_code(403);
    exit;
}
if ($path === '/clients/noi-vpn.apk') {
    $apk = dirname(__DIR__, 2) . '/public/clients/noi-vpn.apk';
    if (!is_file($apk)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="noi-vpn.apk"');
    readfile($apk);
    exit;
}
if (preg_match('#^/(?:theme/default/assets|assets/admin)/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_. -]+\.(?:png|ttf|eot|woff2?|svg|js|css)$#D', rawurldecode($path))) {
    return false;
}
if ($path === '/api/v1/passport/comm/sendEmailVerify' || $path === '/api/v1/passport/auth/forget') {
    http_response_code(422);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['message' => 'Bản chạy thử không gửi email. Bạn có thể đăng ký một tài khoản thử khác.']);
    exit;
}
$routes = [
    'guest/comm/config', 'passport/comm/pv', 'user/comm/config', 'user/checkLogin',
    'user/getStat', 'user/notice/fetch', 'user/knowledge/fetch', 'user/server/fetch',
    'user/ticket/fetch', 'user/invite/fetch', 'user/invite/details', 'user/invite/save',
    'user/stat/getTrafficLog', 'user/update', 'user/resetSecurity',
    'passport/auth/login', 'passport/auth/register', 'passport/auth/token2Login',
    'passport/auth/deleteAccount', 'user/deleteAccount',
    'app/login', 'app/register', 'app/nodes', 'user/info', 'user/getSubscribe',
    'user/devices', 'user/devices/remove', 'user/plan/fetch', 'user/getQuickLoginUrl',
    'user/logout', 'user/changePassword', 'user/order/save', 'user/order/detail',
    'user/order/fetch', 'user/order/getPaymentMethod', 'user/order/check',
    'user/order/cancel', 'user/order/checkout',
];
if (str_starts_with($path, '/api/v1/user/') && !in_array(substr($path, 8), $routes, true)) {
    http_response_code(422);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['message' => 'Tính năng này cần máy chủ V2Board đầy đủ và không khả dụng trong bản thử Windows.']);
    exit;
}
if (!in_array($path, ['/', '/admin', '/delete-account'], true) && !preg_match('#^/[0-9a-f]{8}$#D', $path) && !str_starts_with($path, '/api/v1/')) {
    http_response_code(404);
    exit;
}
require __DIR__ . '/bootstrap.php';
// Permit admin sign-in and only the three actions used by the local device demo.
// Laravel's admin middleware still authenticates each of these requests.
$panel = '/' . hash('crc32b', config('app.key'));
if ($path === '/admin') {
    header('Location: ' . $panel . '#/devices', true, 302);
    exit;
}
$admin = substr($panel, 1) . '/user/';
array_push($routes, substr($panel, 1) . '/auth/login', $admin . 'devices', $admin . 'devices/remove', $admin . 'deviceAlerts');
if (!in_array($path, ['/', '/delete-account', $panel], true) && !in_array(substr($path, 8), $routes, true)) {
    http_response_code(404);
    exit;
}
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
