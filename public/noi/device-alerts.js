import { icon } from './icons.js';

// Imported only by admin pages. The VPN client never polls this endpoint.
export function watchAlerts({target, path, api, esc, date, dialog, run, actions, demo}) {
    const box = document.createElement('section');
    box.hidden = true;
    if (actions) {
        box.className = 'card sharing-alerts';
        box.setAttribute('aria-labelledby', 'sharing-title');
        box.tabIndex = -1;
        target.querySelector('.admin-tools').after(box);
    } else {
        box.className = 'sharing-banner';
        target.prepend(box);
    }

    let page = 1;
    let request = 0;
    let stopped = false;
    let loading = false;
    let jump = actions && new URLSearchParams(location.hash.split('?')[1]).has('alerts');

    function duration(seconds) {
        const minutes = Math.floor(seconds / 60);
        return minutes < 60 ? minutes + ' phút' : Math.floor(minutes / 60) + ' giờ ' + minutes % 60 + ' phút';
    }
    function row(d, i) {
        const nodes = d.nodes.map(node => node.toUpperCase().replace(':', ' #')).join(', ');
        const name = d.name || 'Thiết bị ' + d.slot;
        return `<article class="sharing-row">
            <div class="sharing-device"><span class="tile">${icon('phone',21)}</span>
                <div class="device-name"><strong>${esc(name)}</strong>
                    <small>${esc(d.email)} · #${esc(d.id)}</small></div>
                <span class="status ${d.active ? 'muted' : 'past'}">${d.active ? 'Đang ghi nhận' : 'Đã ghi nhận'}</span>
            </div>
            <div class="sharing-facts"><strong>${esc(d.ip_count)} IP trong ${duration(d.last_seen_at - d.since)}</strong>
                <span>${esc(nodes)}</span>${d.mixed_family ? '<span>IPv4 và IPv6</span>' : ''}
            </div>
            <small>Gần nhất · ${date(d.last_seen_at, true)}</small>
            <div class="sharing-actions">
                <button class="link" type="button" data-inspect="${i}">Xem tài khoản ${icon('chevron',15)}</button>
                <button class="remove" type="button" data-revoke="${i}" aria-label="Gỡ ${esc(name)} của ${esc(d.email)}">
                    ${icon('remove',16)} Gỡ thiết bị</button>
            </div>
        </article>`;
    }
    function status(result) {
        if (demo) return 'Dữ liệu mô phỏng trên máy tính. Bản thử không nhận lưu lượng VPN.';
        if (!result.running) return 'Chưa có lượt kiểm tra gần đây. Hãy kiểm tra lịch chạy của V2Board.';
        if (!result.reporting_nodes) return 'Chưa nhận được báo cáo gần đây từ node.' +
            (result.last_report_at ? ' Lần cuối · ' + date(result.last_report_at, true) : '');
        return `${result.reporting_nodes} node gửi báo cáo · ${result.observed_devices} thiết bị có IP · Kiểm tra lúc ${date(result.scanned_at, true)}`;
    }
    function draw(result, error = '') {
        if (!actions) {
            box.hidden = !error && !result.total;
            if (box.hidden) return;
            const message = error ? 'Chưa tải được cảnh báo thiết bị' : result.active_count
                ? `${result.active_count} UUID đang hoạt động từ nhiều IP`
                : `${result.total} UUID có cảnh báo trong 24 giờ qua`;
            box.innerHTML = `<a href="#/account?alerts=1">${icon('info',21)}
                <span>${esc(message)}${demo ? ' · Mô phỏng' : ''}</span>${icon('arrow',18)}</a>`;
            return;
        }
        box.hidden = false;
        box.innerHTML = `<div class="row section-heading"><h2 id="sharing-title">Cảnh báo dùng chung UUID</h2>
            <button type="button" class="icon-button" data-reload aria-label="Làm mới cảnh báo" title="Làm mới cảnh báo">${icon('refresh',18)}</button>
        </div>`;
        box.querySelector('[data-reload]').onclick = () => reload(page, true);
        if (error) {
            box.insertAdjacentHTML('beforeend', `<p data-error role="alert">${esc(error)}</p>`);
        } else if (!result.enabled) {
            box.insertAdjacentHTML('beforeend', '<p>Đã tắt cảnh báo trong cấu hình máy chủ.</p>');
        } else {
            box.insertAdjacentHTML('beforeend', `<small class="sharing-health">${esc(status(result))}</small>
                <p class="sharing-hint">${icon('info',18)}<span>Cảnh báo xuất hiện khi ít nhất 3 báo cáo cho thấy cùng một UUID hoạt động từ 2 IP trở lên trong ít nhất 2 phút. Một máy dùng cả Wi-Fi và 4G hoặc cả IPv4 và IPv6 có thể gây báo nhầm. Hệ thống không tự khóa.</span></p>
                ${result.total ? `<div class="sharing-total"><strong>${result.active_count} đang ghi nhận</strong> · ${result.total} trong 24 giờ qua</div>` : ''}
                ${result.data.map(row).join('') || '<p class="sharing-none">Chưa có cảnh báo trong 24 giờ qua.</p>'}
                ${result.pages > 1 ? `<div class="row sharing-pager">
                    <button class="icon-button" type="button" data-prev aria-label="Trang trước" ${page === 1 ? 'disabled' : ''}>${icon('back',18)}</button>
                    <small>Trang ${page} / ${result.pages}</small>
                    <button class="icon-button" type="button" data-next aria-label="Trang sau" ${page === result.pages ? 'disabled' : ''}>${icon('arrow',18)}</button>
                </div>` : ''}`);
            box.querySelectorAll('[data-inspect]').forEach(button => {
                button.onclick = () => run(button, () => actions.inspect(result.data[button.dataset.inspect]));
            });
            box.querySelectorAll('[data-revoke]').forEach(button => {
                button.onclick = () => actions.remove(result.data[button.dataset.revoke]);
            });
            const prev = box.querySelector('[data-prev]');
            const next = box.querySelector('[data-next]');
            if (prev) prev.onclick = () => { jump = true; reload(page - 1); };
            if (next) next.onclick = () => { jump = true; reload(page + 1); };
        }
        if (jump) {
            box.focus({preventScroll:true});
            box.scrollIntoView({block:box.offsetHeight > innerHeight * .8 ? 'start' : 'center'});
            jump = false;
        }
    }

    async function reload(wanted = page, manual = false) {
        if (stopped || !box.isConnected) return;
        const id = ++request;
        loading = true;
        if (manual) box.querySelector('[data-reload]').disabled = true;
        try {
            const result = await api(path + '/user/deviceAlerts?page=' + wanted, null, true);
            if (stopped || id !== request || !box.isConnected) return;
            page = result.page || 1;
            draw(result);
            if (!result.enabled) cancelPolling();
        } catch (e) {
            if (!stopped && id === request && box.isConnected) draw(null, e.message);
        } finally {
            if (id === request) {
                loading = false;
                if (manual && box.isConnected) box.querySelector('[data-reload]')?.focus({preventScroll:true});
            }
        }
    }
    function refreshVisible() {
        const focus = document.activeElement;
        if (!document.hidden && !dialog.open && !loading && (focus === box || !box.contains(focus))) reload();
    }
    function cancelPolling() {
        clearInterval(timer);
        document.removeEventListener('visibilitychange', refreshVisible);
    }
    const timer = setInterval(refreshVisible, 60000);
    document.addEventListener('visibilitychange', refreshVisible);
    reload();
    return {
        reload,
        stop() {
            stopped = true;
            cancelPolling();
        },
    };
}
