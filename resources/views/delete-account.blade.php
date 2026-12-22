<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>Xóa tài khoản · {{ $title }}</title>
    <style>
        :root{--bg:#f6f6fc;--card:#fff;--ink:#1a1832;--muted:#66647e;--line:#dad8e8;--accent:#5235db;--red:#bc2945;--rose:#ffeef1}
        @media (prefers-color-scheme:dark){:root{--bg:#10101c;--card:#1c1b2d;--ink:#f7f6ff;--muted:#b3b0ca;--line:#46415e;--accent:#b8acff;--red:#ffabae;--rose:#421f33}}
        *{box-sizing:border-box}
        body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
        main{max-width:560px;margin:0 auto;padding:32px 20px 48px}
        h1{font-size:28px;line-height:1.2;margin:4px 0 12px}h2{font-size:18px;margin:26px 0 6px}
        p{margin:0 0 10px}ul{margin:0;padding-left:20px}li{margin:4px 0}.muted{color:var(--muted)}
        form{background:var(--card);border-radius:20px;padding:20px;margin-top:28px}
        label{display:block;font-weight:600;margin-bottom:14px}
        input:not([type=checkbox]){display:block;width:100%;margin-top:6px;padding:13px 14px;font:inherit;color:inherit;background:transparent;border:1px solid var(--line);border-radius:12px}
        .agree{display:flex;gap:10px;font-weight:400;align-items:flex-start}.agree input{width:20px;height:20px;margin:2px 0 0;flex:none}
        button{width:100%;min-height:52px;border:0;border-radius:15px;background:var(--rose);color:var(--red);font:inherit;font-weight:700;cursor:pointer}
        button:disabled{opacity:.6;cursor:default}
        a{color:var(--accent)}:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
        [role=status]{margin:14px 0 0;min-height:1.5em}.error{color:var(--red)}
    </style>
</head>
<body>
<main>
    <p class="muted">{{ $title }}</p>
    <h1>Xóa tài khoản</h1>
    <p>Dùng trang này để xóa tài khoản {{ $title }} mà bạn đăng nhập trong ứng dụng VioFox VPN hoặc trên web. Tài khoản bị xóa ngay và không khôi phục được.</p>
    <p>Trong ứng dụng, bạn cũng có thể vào <b>Tài khoản</b> → <b>Xóa tài khoản</b>.</p>

    <h2>Dữ liệu bị xóa</h2>
    <ul>
        <li>Email, mật khẩu và liên kết Telegram</li>
        <li>Các thiết bị đã liên kết và mọi phiên đăng nhập</li>
        <li>Gói đang dùng, số dư và hoa hồng chưa rút</li>
        <li>Lịch sử lưu lượng, yêu cầu hỗ trợ, mã mời và nhật ký email</li>
    </ul>

    <h2>Dữ liệu được giữ lại</h2>
    <ul>
        <li>Đơn hàng và hoa hồng phục vụ đối soát, không còn gắn với tài khoản hay email. Đơn chưa thanh toán sẽ bị hủy.</li>
        @if ($trial)
            <li>Mã băm của email trong 180 ngày, để mỗi email chỉ nhận gói dùng thử một lần.</li>
        @endif
    </ul>

    <form id="form">
        <label>Email<input name="email" type="email" autocomplete="username" required></label>
        <label>Mật khẩu<input name="password" type="password" autocomplete="current-password" minlength="8" required></label>
        <label class="agree"><input type="checkbox" required><span>Tôi hiểu gói và số dư còn lại sẽ mất, không khôi phục được.</span></label>
        <button>Xóa tài khoản vĩnh viễn</button>
        <p role="status" id="status"></p>
        <p class="muted">Quên mật khẩu? <a href="/#/forgetpassword">Đặt lại mật khẩu</a> rồi quay lại trang này.</p>
    </form>
</main>
<script>
    const form = document.getElementById('form'), note = document.getElementById('status');
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const button = form.querySelector('button');
        button.disabled = true;
        note.className = '';
        note.textContent = 'Đang xóa tài khoản…';
        try {
            const response = await fetch('/api/v1/passport/auth/deleteAccount', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', Accept: 'application/json', 'Content-Language': 'vi-VN'},
                body: JSON.stringify({email: form.email.value.trim(), password: form.password.value}),
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok || result.data !== true) throw new Error(result.message || 'Chưa xóa được tài khoản. Vui lòng thử lại.');
            localStorage.removeItem('authorization');
            const done = document.createElement('p');
            done.setAttribute('role', 'status');
            done.textContent = 'Đã xóa tài khoản. Bạn có thể gỡ ứng dụng khỏi điện thoại.';
            form.replaceChildren(done);
        } catch (error) {
            note.className = 'error';
            note.textContent = error instanceof TypeError ? 'Không kết nối được máy chủ. Vui lòng thử lại.' : error.message;
            button.disabled = false;
        }
    });
</script>
</body>
</html>
