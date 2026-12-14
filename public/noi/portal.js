import { icon } from './icons.js';
import { billing } from './billing.js';

const root = document.querySelector('#root');
const settings = root.dataset;
const dialog = document.querySelector('#dialog');
const toast = document.querySelector('#toast');
const sessionKey = 'noi.web.session';
let token = sessionStorage.getItem(sessionKey);
let generation = 0;
let timer;
let alertMonitor;
const menus = {
    dashboard: ['home', 'Tổng quan'],
    devices: ['devices', 'Thiết bị'],
    plans: ['plan', 'Gói cước'],
    orders: ['bills', 'Đơn hàng'],
    account: ['user', 'Tài khoản'],
};

function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'}[c]));
}
function safeUrl(value) {
    if (!value) return '';
    try {
        const u = new URL(value, location.origin);
        return u.protocol === 'https:' || u.origin === location.origin ? u.href : '';
    } catch { return ''; }
}
function date(ts, time = false) {
    return ts ? new Date(Number(ts) * 1000).toLocaleString('vi-VN', {
        day: '2-digit', month: '2-digit', year: 'numeric', ...(time && { hour: '2-digit', minute: '2-digit' })
    }) : 'Không giới hạn';
}
function bytes(value) {
    let n = Math.max(0, Number(value) || 0);
    let i = 0;
    while (n >= 1024 && i < 4) { n /= 1024; i++; }
    return n.toLocaleString('vi-VN', {maximumFractionDigits: 1}) + ' ' + ['B','KB','MB','GB','TB'][i];
}
function money(value) {
    const currency = /^[A-Z]{3}$/.test(settings.currency) ? settings.currency : 'VND';
    return new Intl.NumberFormat('vi-VN', { style: 'currency', currency }).format(Number(value) / 100);
}
function note(text, error = false) {
    clearTimeout(timer);
    toast.classList.toggle('warn', error);
    toast.textContent = text;
    toast.hidden = false;
    timer = setTimeout(() => { toast.hidden = true; }, 4500);
}
function navigate(name) {
    const next = '#/' + name;
    if (location.hash === next) render();
    else location.hash = next;
}
function endSession(message) {
    sessionStorage.removeItem(sessionKey);
    token = null;
    dialog.close();
    navigate('login');
    if (message) note(message);
}
async function api(path, payload, full = false) {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 18000);
    let response;
    const headers = { Accept: 'application/json', 'Content-Language': 'vi-VN' };
    const currentToken = token;
    if (currentToken && !path.startsWith('passport/')) headers.Authorization = 'Bearer ' + currentToken;
    if (payload) headers['Content-Type'] = 'application/json';
    try {
        response = await fetch('/api/v1/' + path, {
            headers, method: payload ? 'POST' : 'GET', body: payload ? JSON.stringify(payload) : undefined,
            cache: 'no-store', credentials: 'same-origin', signal: controller.signal,
        });
    } catch {
        throw new Error('Chưa kết nối được với máy chủ. Hãy kiểm tra mạng và thử lại.');
    } finally { clearTimeout(timeout); }
    const json = await response.json().catch(() => null);
    if (!json) throw new Error('Máy chủ trả về dữ liệu không hợp lệ.');
    if (!response.ok) {
        if (response.status === 401 && token && token === currentToken) endSession('Phiên đăng nhập đã hết hạn.');
        throw new Error(Object.values(json.errors || {}).flat()[0] || json.message || 'Không thể thực hiện yêu cầu.');
    }
    return full ? json : json.data;
}
function showError(scope, message) {
    const target = scope?.querySelector('[data-error]');
    if (target && target.isConnected) {
        target.hidden = false;
        target.textContent = message;
    } else note(message, true);
}
async function run(button, action) {
    if (!button || button.disabled) return;
    const scope = button.closest('form,dialog');
    const error = scope?.querySelector('[data-error]');
    if (error) error.hidden = true;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    try { await action(); }
    catch (e) { showError(scope, e.message); }
    finally { button.disabled = false; button.removeAttribute('aria-busy'); }
}
function modal(title, body) {
    dialog.innerHTML = `<div class="dialog-head"><h2 id="dialog-title">${esc(title)}</h2>
        <button type="button" class="icon-button" aria-label="Đóng" data-close>${icon('close')}</button></div>
        ${body}<div role="alert" data-error hidden></div>`;
    if (!dialog.open) dialog.showModal();
    dialog.querySelector('[data-close]').onclick = () => dialog.close();
}
dialog.onclick = e => { if (e.target === dialog) {
    const b = dialog.getBoundingClientRect();
    if (e.clientX < b.left || e.clientX > b.right || e.clientY < b.top || e.clientY > b.bottom) dialog.close();
} };
function brand() {
    return `<span class="brand"><img src="/noi/mark.svg" alt="" width="42" height="42">${esc(settings.brand)}</span>`;
}
function download(label = 'Tải app Android') {
    const url = safeUrl(settings.apk);
    return url ? `<a class="download" href="${esc(url)}" download rel="noopener">${icon('android', 23)}${label}${icon('download', 16)}</a>` : '';
}
function passwordField(label, name = 'password', current = true, forgot = false) {
    return `<div class="field"><div class="row"><label for="${name}">${label}</label>
        ${forgot ? '<a href="#/forgot">Quên mật khẩu?</a>' : ''}</div>
        <div class="input">${icon('lock',19)}<input id="${name}" name="${name}" type="password" required
        placeholder="${current ? 'Nhập mật khẩu' : 'Tối thiểu 8 ký tự'}" minlength="8" maxlength="64" autocomplete="${current ? 'current-password' : 'new-password'}">
        <button type="button" class="icon-button" data-eye aria-label="Hiện mật khẩu">${icon('eye',19)}</button></div></div>`;
}
document.addEventListener('click', e => {
    const button = e.target.closest('[data-eye]');
    if (!button) return;
    const input = button.previousElementSibling;
    const visible = input.type === 'password';
    input.type = visible ? 'text' : 'password';
    button.innerHTML = icon(visible ? 'eyeOff' : 'eye', 19);
    button.setAttribute('aria-label', visible ? 'Ẩn mật khẩu' : 'Hiện mật khẩu');
});
let captchaLoader;
function mountCaptcha() {
    if (!settings.captcha) return;
    const target = document.querySelector('#captcha');
    if (!target) return;
    if (!captchaLoader) captchaLoader = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://www.google.com/recaptcha/api.js?render=explicit&hl=vi';
        script.onload = () => window.grecaptcha.ready(resolve);
        script.onerror = reject;
        document.head.append(script);
    });
    captchaLoader.then(() => {
        if (target.isConnected) target.dataset.id = window.grecaptcha.render(target, {sitekey:settings.captcha});
    }).catch(() => note('Không tải được bước xác minh. Hãy tải lại trang.', true));
}
function authPage(page, query) {
    const register = page === 'register' && settings.registration === '1';
    const forgot = page === 'forgot';
    const login = !register && !forgot;
    const code = forgot || (register && settings.emailVerify === '1');
    const title = register ? 'Tạo tài khoản' : forgot ? 'Đặt lại mật khẩu' : 'Đăng nhập';
    const hint = register ? 'Tạo tài khoản để chọn gói và kết nối VPN.' : forgot
        ? 'Nhận mã xác nhận qua email để tạo mật khẩu mới.' : 'Quản lý gói cước và thiết bị của bạn.';
    const invite = query.get('code') || new URLSearchParams(location.search).get('code') || '';
    const terms = safeUrl(settings.tos);
    root.innerHTML = `<main class="auth-screen">
        <section class="cover"><div class="cover-head">${brand()}${download('Tải app')}</div>
        <div class="cover-text"><h2>Kết nối riêng tư,<br>dù bạn ở đâu.</h2>
        <span>${icon('pin',16)} Vịnh Hạ Long, Việt Nam</span></div></section>
        <section class="auth-side">
            <div class="auth-download">${download()}</div>
            <div class="auth-content">
                <h1>${title}</h1><p class="lede">${hint}</p>
                <form id="auth">
                    <div class="field"><label for="email">Email</label><div class="input">${icon('mail',19)}
                    <input type="email" name="email" id="email" placeholder="ban@example.com" autocomplete="email" required maxlength="64"></div></div>
                    ${code ? `<div class="field"><label for="email_code">Mã xác nhận</label><div class="input">
                        <input id="email_code" name="email_code" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" autocomplete="one-time-code" placeholder="6 chữ số" required>
                        <button class="link" id="send" type="button">Gửi mã</button></div></div>` : ''}
                    ${passwordField(forgot ? 'Mật khẩu mới' : 'Mật khẩu', 'password', login, login)}
                    ${register ? `<div class="field"><label for="invite_code">Mã mời ${settings.invite==='1' ? '' : '<small>(nếu có)</small>'}</label>
                        <div class="input"><input id="invite_code" name="invite_code" placeholder="Nhập mã mời" value="${esc(invite)}" ${settings.invite==='1'?'required':''}></div></div>` : ''}
                    ${!login && settings.captcha ? '<div id="captcha"></div>' : ''}
                    ${register && terms ? `<label class="terms"><input type="checkbox" required>Tôi đồng ý với <a href="${esc(terms)}" rel="noopener" target="_blank">điều khoản sử dụng</a>.</label>` : ''}
                    <div data-error hidden role="alert"></div>
                    <button class="primary wide" type="submit">${title} ${icon('arrow', 20)}</button>
                </form>
                <div class="auth-switch">${login ? (settings.registration === '1' ? 'Bạn chưa có tài khoản? <a href="#/register">Đăng ký</a>' : '') : '<a href="#/login">Quay lại đăng nhập</a>'}</div>
            </div>
            <p class="auth-note">${icon('shield',17)}Đăng nhập trên web không tính vào giới hạn thiết bị.</p>
        </section>
    </main>`;
    mountCaptcha();
    const form = document.querySelector('#auth');
    const captcha = () => {
        const id = document.querySelector('#captcha')?.dataset.id;
        return id === undefined ? '' : window.grecaptcha.getResponse(Number(id));
    };
    const resetCaptcha = () => {
        const id = document.querySelector('#captcha')?.dataset.id;
        if (id !== undefined) window.grecaptcha.reset(Number(id));
    };
    const send = document.querySelector('#send');
    if (send) send.onclick = () => run(send, async () => {
        if (!form.email.reportValidity()) return;
        try {
            await api('passport/comm/sendEmailVerify', { email: form.email.value.trim(), isforget: Number(forgot), recaptcha_data: captcha() });
            note('Đã gửi mã xác nhận. Hãy kiểm tra email của bạn.');
            form.email_code.focus();
        } finally { resetCaptcha(); }
    });
    form.onsubmit = e => {
        e.preventDefault();
        run(form.querySelector('[type=submit]'), async () => {
            const values = Object.fromEntries(new FormData(form));
            if (register && settings.captcha) values.recaptcha_data = captcha();
            try {
                const data = await api('passport/auth/' + (forgot ? 'forget' : register ? 'register' : 'login'), values);
                if (forgot) {
                    note('Đã đổi mật khẩu. Hãy đăng nhập lại.');
                    navigate('login');
                } else beginSession(data, page);
            } finally { resetCaptcha(); }
        });
    };
}
function beginSession(data, requested) {
    if (!data?.auth_data) throw new Error('Không tạo được phiên đăng nhập.');
    toast.hidden = true;
    token = data.auth_data;
    sessionStorage.setItem(sessionKey, token);
    history.replaceState(null, '', '#/' + (Object.hasOwn(menus, requested) ? requested : 'dashboard'));
    render();
}
function layout(page, user) {
    const email = esc(user.email);
    document.title = menus[page][1] + ' · ' + settings.brand;
    root.innerHTML = `<div class="shell">
        <aside><a href="#/dashboard" class="nav-brand">${brand()}</a>
            <nav aria-label="Điều hướng chính">${Object.entries(menus).map(([id, [key, label]]) =>
                `<a href="#/${id}" ${page === id ? 'aria-current="page"' : ''}>${icon(key,21)}<span>${label}</span></a>`).join('')}</nav>
            <div class="nav-end">${download()}<button class="logout" data-logout>${icon('logout')}Đăng xuất</button></div>
        </aside>
        <main class="workspace">
            <header class="dashboard-head"><h1>${menus[page][1]}</h1><div class="row">
                <button type="button" class="icon-button refresh" aria-label="Làm mới" title="Làm mới" data-refresh>${icon('refresh',18)}</button>
                <a class="identity" href="#/account" aria-label="Tài khoản ${email}"><span class="avatar">${esc(user.email[0].toUpperCase())}</span>
                <span>${email}</span>${icon('chevron',16)}</a></div></header>
            <div id="content"></div>
        </main>
    </div>`;
    document.querySelector('[data-refresh]').onclick = () => render();
    document.querySelector('[data-logout]').onclick = logout;
    return document.querySelector('#content');
}
async function logout() {
    try { await api('user/logout', {}); }
    catch { endSession('Đã đăng xuất trên trình duyệt này. Máy chủ chưa xác nhận.'); return; }
    endSession('Đã đăng xuất.');
}
function deviceRows(devices, admin = false) {
    if (!devices.length) return `<div class="empty"><span class="tile">${icon('phone',26)}</span><h3>Chưa có thiết bị</h3>
        <p>Đăng nhập trên ứng dụng Android để thêm thiết bị đầu tiên.</p>${download()}</div>`;
    return devices.map((d, i) => `<div class="device-row"><span class="tile">${icon('phone',22)}</span>
        <div class="device-name"><strong>${esc(d.name || 'Thiết bị ' + d.slot)}</strong><small>${admin ? '#' + d.id + ' · ' : ''}Đăng nhập gần nhất · ${date(d.last_login_at, true)}</small></div>
        <span class="status ${d.within_limit ? '' : 'muted'}">${d.within_limit ? 'Đã đăng ký' : 'Vượt giới hạn'}</span>
        <button type="button" class="remove" data-remove="${i}" aria-label="Gỡ ${esc(d.name || 'thiết bị ' + d.slot)}">${icon('remove',17)}<span>Gỡ</span></button></div>`).join('');
}
function deviceCard(devices, all) {
    return `<section class="card devices"><div class="row section-heading"><h2>Thiết bị đã đăng ký</h2>
        ${all ? '' : `<a class="link" href="#/devices">Quản lý ${icon('chevron',16)}</a>`}</div>
        ${deviceRows(all ? devices : devices.slice(0,3))}</section>`;
}
async function monitorAlerts(target, path, actions) {
    if (typeof path !== 'string' || !/^[\w-]+$/.test(path)) return;
    const id = generation;
    try {
        const {watchAlerts} = await import('./device-alerts.js');
        if (id !== generation || !target.isConnected) return;
        alertMonitor = watchAlerts({target, path, api, esc, date, dialog, run, actions, demo:settings.demo === '1'});
    } catch {
        if (id === generation) note('Không tải được mục cảnh báo thiết bị.', true);
    }
}
function adminTools(target, path) {
    if (typeof path !== 'string' || !/^[\w-]+$/.test(path)) return;
    const profile = target.querySelector('.account-profile');
    profile.insertAdjacentHTML('afterend', `<section class="card admin-tools">
        <div class="row section-heading"><h2>Quản trị thiết bị</h2>
            ${settings.demo === '1' ? '' : `<a class="link" target="_blank" rel="noopener" href="/${path}">Mở V2Board ${icon('arrow',16)}</a>`}
        </div>
        <form id="lookup"><div class="field"><label for="lookup-email">Email của khách hàng</label>
            <div class="input">${icon('mail',19)}<input id="lookup-email" type="email" required maxlength="64"
                name="email" placeholder="khach@example.org" autocomplete="off">
                <button class="link" type="submit">Tra cứu</button></div></div>
            <div role="alert" data-error hidden></div></form>
        <div id="lookup-result" aria-live="polite"></div>
    </section>`);
    const form = target.querySelector('#lookup');
    const result = target.querySelector('#lookup-result');
    const remove = (device, account) => {
        confirmRemoval({...device, user_id:account.id}, account.email, async () => {
            await api(path + '/user/devices/remove', {user_id:account.id, device_id:device.id});
            if (!form.isConnected) return;
            dialog.close();
            note('Đã gỡ thiết bị của ' + account.email + '.');
            alertMonitor?.reload();
            const current = form.email.value.trim();
            if (current.toLowerCase() === account.email.toLowerCase()) {
                try { await lookup(current); } catch (e) { showError(form, e.message); }
            }
        });
    };
    const lookup = async email => {
        result.replaceChildren();
        const found = await api(path + '/user/devices', {email}, true);
        if (!result.isConnected || form.email.value.trim() !== email) return;
        const account = found.account;
        result.innerHTML = `<p>${esc(account.email)} · <strong>${found.data.length}/${found.device_limit ?? '∞'} thiết bị</strong></p>
            ${found.data.length ? deviceRows(found.data, true) : '<p>Tài khoản chưa liên kết thiết bị.</p>'}`;
        result.querySelectorAll('[data-remove]').forEach(button => button.onclick = () => {
            remove(found.data[Number(button.dataset.remove)], account);
        });
    };
    form.email.oninput = () => result.replaceChildren();
    form.onsubmit = event => {
        event.preventDefault();
        run(form.querySelector('button'), () => lookup(form.email.value.trim()));
    };
    monitorAlerts(target, path, {
        inspect: async device => {
            form.email.value = device.email;
            form.querySelector('[data-error]').hidden = true;
            await lookup(device.email);
            if (form.isConnected) form.scrollIntoView({block:'center'});
        },
        remove: device => remove(device, {id:device.user_id, email:device.email}),
    });
}
function confirmRemoval(device, email, action) {
    modal('Gỡ thiết bị?', `<p>Máy <strong>${esc(device.name || 'Thiết bị ' + device.slot)}</strong> của
        ${esc(email)} sẽ bị đăng xuất. Quyền VPN của máy sẽ bị thu hồi khi máy chủ đồng bộ.</p>
        ${device.user_id ? `<p>Mã thiết bị · #${device.id}</p>` : ''}
        ${device.ip_count ? '<p>Các máy dùng bản sao của UUID này cũng sẽ mất quyền kết nối. Các UUID khác vẫn được giữ.</p>' : ''}
        <div class="actions"><button class="secondary" data-cancel>Giữ lại</button><button class="danger" data-confirm>Gỡ thiết bị</button></div>`);
    dialog.querySelector('[data-cancel]').onclick = () => dialog.close();
    const confirm = dialog.querySelector('[data-confirm]');
    confirm.onclick = () => run(confirm, action);
}
function drawAccount(target, page, user, sub, devices) {
    const limit = sub.device_limit ?? '∞';
    const count = devices.length;
    const hasPlan = !!sub.plan;
    const used = Number(sub.u) + Number(sub.d);
    const total = Number(sub.transfer_enable);
    const status = { ACTIVE:'Đang hoạt động', NO_PLAN:'Chưa mua gói', PLAN_EXPIRED:'Đã hết hạn', TRAFFIC_EXHAUSTED:'Hết dung lượng' };
    const installation = `<section class="card install"><div><h2>Kết nối trên Android</h2>
        <p>Nhập địa chỉ máy chủ này trong ứng dụng rồi đăng nhập bằng tài khoản của bạn.</p>
        <button data-copy class="address" title="Sao chép địa chỉ">${esc(location.origin)}${icon('copy',16)}</button></div>${download()}</section>`;
    if (page === 'dashboard') {
        const percentage = total ? Math.min(100, Math.round(used / total * 100)) : 0;
        target.innerHTML = `<section class="plan-hero">
            <span class="status">${status[sub.plan_status] || 'Gói của bạn'}</span>
            <h2>${hasPlan ? esc(sub.plan.name) : 'Chọn gói để kết nối'}</h2>
            <p>${hasPlan ? (sub.expired_at ? 'Hạn sử dụng · ' + date(sub.expired_at) : 'Không giới hạn thời gian') : 'Bạn có thể đăng ký một thiết bị trước khi mua gói.'}</p>
            <a class="lime" href="#/plans">${hasPlan ? 'Gia hạn hoặc đổi gói' : 'Xem gói cước'} ${icon('arrow',18)}</a>
        </section><div class="metrics">
            <section class="card metric"><div class="metric-label">${icon('data',18)}Dung lượng đã dùng</div>
            <div class="figure">${bytes(used)} <span>/ ${bytes(total)}</span></div>
            <div class="bar" role="progressbar" aria-label="Dung lượng đã dùng" aria-valuenow="${percentage}" aria-valuemin="0" aria-valuemax="100"><i style="width:${percentage}%"></i></div>
            <small>${hasPlan ? 'Còn lại ' + bytes(total-used) : 'Chưa có dung lượng VPN'}</small></section>
            <section class="card metric"><div class="metric-label">${icon('devices',19)}Thiết bị đã đăng ký</div>
            <div class="figure">${count} <span>/ ${limit} thiết bị</span></div>
            <div class="bar"><i style="width:${sub.device_limit ? Math.min(count/sub.device_limit*100,100) : 0}%"></i></div>
            <small>${sub.device_limit == null ? 'Không giới hạn thiết bị' : count >= limit ? 'Đã đủ số thiết bị cho phép' : 'Có thể thêm ' + (limit - count) + ' thiết bị'}</small></section>
        </div>${deviceCard(devices, false)}${installation}`;
        monitorAlerts(target, user.admin_path);
    } else if (page === 'devices') {
        target.innerHTML = `<p class="page-lede">Đã đăng ký <strong>${count}/${limit}</strong> thiết bị. Gỡ máy cũ để dành chỗ cho máy mới.</p>
            ${deviceCard(devices, true)}${installation}`;
    } else if (page === 'account') {
        target.innerHTML = `<section class="card account-profile"><span class="avatar">${esc(user.email[0].toUpperCase())}</span>
            <div><h2>${esc(user.email)}</h2><p>Số dư · ${money(user.balance)}</p></div>
            <button class="secondary" data-exit>${icon('logout',17)} Đăng xuất</button></section>
            <section class="card password-card"><h2>Đổi mật khẩu</h2>
            <p>Sau khi đổi mật khẩu, bạn cần đăng nhập lại trên các thiết bị.</p>
            <form id="change">${passwordField('Mật khẩu hiện tại','old_password')}${passwordField('Mật khẩu mới','new_password', false)}
            <div role="alert" data-error hidden></div><button class="primary">Lưu mật khẩu</button></form></section>${installation}`;
        target.querySelector('[data-exit]').onclick = logout;
        adminTools(target, user.admin_path);
        const form = target.querySelector('#change');
        form.onsubmit = e => {
            e.preventDefault();
            run(form.querySelector('.primary'), async () => {
                await api('user/changePassword', Object.fromEntries(new FormData(form)));
                endSession('Đã đổi mật khẩu. Hãy đăng nhập lại.');
            });
        };
    }
    target.querySelector('[data-copy]')?.addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(location.origin); note('Đã sao chép địa chỉ máy chủ.'); }
        catch { modal('Địa chỉ máy chủ', `<div class="input"><input readonly value="${esc(location.origin)}"></div>`); dialog.querySelector('input').select(); }
    });
    target.querySelectorAll('[data-remove]').forEach(button => button.onclick = () => {
        const device = devices[Number(button.dataset.remove)];
        confirmRemoval(device, user.email, async () => {
            await api('user/devices/remove', {device_id:device.id});
            dialog.close(); note('Đã gỡ thiết bị.'); render();
        });
    });
}
async function render() {
    alertMonitor?.stop();
    alertMonitor = null;
    const id = ++generation;
    const [hash, params] = location.hash.replace(/^#\/?/, '').split('?');
    const query = new URLSearchParams(params);
    dialog.close();
    document.title = settings.brand;
    if (hash === 'login' && query.has('verify')) {
        const verification = query.get('verify');
        history.replaceState(null, '', '#/login');
        try {
            const data = await api('passport/auth/token2Login', {verify: verification});
            if (id === generation) beginSession(data, query.get('redirect'));
            return;
        } catch (e) { note(e.message, true); }
    }
    if (!token) { authPage(hash, query); return; }
    const page = Object.hasOwn(menus, hash) ? hash : hash.startsWith('order') ? 'orders' : 'dashboard';
    try {
        const [user, sub, devices] = await Promise.all([
            api('user/info'), api('user/getSubscribe'), api('user/devices'),
        ]);
        if (id !== generation || !token) return;
        const target = layout(page, user);
        if (page === 'plans' || page === 'orders') {
            target.innerHTML = '<p class="page-lede" role="status">Đang tải…</p>';
            await billing({page, target, sub, api, esc, safeUrl, money, date, modal, dialog, run, note, navigate});
        } else drawAccount(target, page, user, sub, devices);
    } catch (e) {
        if (id !== generation || !token) return;
        const target = document.querySelector('#content') || root;
        target.innerHTML = `<div class="empty"><h2>Chưa tải được dữ liệu</h2><p>${esc(e.message)}</p>
            <div class="actions"><button class="secondary" id="exit">Đăng xuất</button><button class="primary" id="retry">Thử lại</button></div></div>`;
        target.querySelector('#retry').onclick = render;
        target.querySelector('#exit').onclick = logout;
    }
}
window.addEventListener('hashchange', render);
render();
