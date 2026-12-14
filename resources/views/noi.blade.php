<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <meta name="theme-color" content="#f7f9f6">
    <meta name="referrer" content="no-referrer">
    <meta name="description" content="Quản lý gói VPN, dung lượng, thiết bị và tải ứng dụng Android của bạn.">
    <title>{{ $brand }}</title>
    <link rel="icon" type="image/svg+xml" href="/noi/mark.svg">
    <link rel="preload" href="/noi/fonts/BeVietnamPro-Regular.ttf" as="font" crossorigin>
    <link rel="preload" href="/noi/fonts/BeVietnamPro-Bold.ttf" as="font" crossorigin>
    <link rel="stylesheet" href="/noi/style.css?v={{ filemtime(public_path('noi/style.css')) }}">
    <script src="/noi/portal.js?v={{ filemtime(public_path('noi/portal.js')) }}" type="module"></script>
</head>
<body>
    <div id="root" data-brand="{{ $brand }}" data-apk="{{ $apk }}" data-currency="{{ $currency }}"
         @if(config('noi_demo')) data-demo="1" @endif
         data-registration="{{ (int)!config('v2board.stop_register', 0) }}"
         data-email-verify="{{ (int)config('v2board.email_verify', 0) }}"
         data-invite="{{ (int)config('v2board.invite_force', 0) }}"
         data-captcha="{{ config('v2board.recaptcha_enable') ? config('v2board.recaptcha_site_key') : '' }}"
         data-tos="{{ config('v2board.tos_url', '') }}">
        <div class="boot"><img src="/noi/mark.svg" width="46" height="46" alt="{{ $brand }}"></div>
    </div>
    <div class="toast" role="status" id="toast" hidden></div>
    <dialog id="dialog" aria-labelledby="dialog-title"></dialog>
    <noscript>Hãy bật JavaScript để đăng nhập và quản lý thiết bị của bạn.</noscript>
</body>
</html>
