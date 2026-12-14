import { icon } from './icons.js';

const periods = {
    month_price:'1 tháng', quarter_price:'3 tháng', half_year_price:'6 tháng', year_price:'1 năm',
    two_year_price:'2 năm', three_year_price:'3 năm', onetime_price:'Một lần', reset_price:'Đặt lại dung lượng',
};
const states = ['Chờ thanh toán','Đang xử lý','Đã hủy','Hoàn tất','Đã quy đổi'];
let qrReady;

async function localQr(text) {
    if (!qrReady) qrReady = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = '/noi/vendor/qrcode.js';
        script.onload = resolve;
        script.onerror = () => reject(new Error('Không tải được trình tạo mã QR.'));
        document.head.append(script);
    });
    await qrReady;
    const qr = window.qrcode(0, 'M');
    qr.addData(String(text));
    qr.make();
    return qr.createDataURL(5, 14);
}

export async function billing(ctx) {
    const {page, target, sub, api, esc, safeUrl, money, date, modal, dialog, run, note, navigate} = ctx;
    const button = (selector, action) => {
        const el = dialog.querySelector(selector);
        if (el) el.onclick = () => run(el, action);
    };
    function checkPayment(trade) {
        button('[data-check]', async () => {
            const status = await api('user/order/check?trade_no=' + encodeURIComponent(trade));
            if (Number(status) === 3) {
                dialog.close();
                note('Thanh toán thành công. Đã cập nhật gói cước.');
                navigate('dashboard');
            } else {
                dialog.querySelector('[data-state]').textContent = states[status] || 'Chưa xác định';
            }
        });
    }
    async function checkout(trade, method) {
        const result = await api('user/order/checkout', { trade_no: trade, method }, true);
        const type = Number(result.type);
        if (type === 1) {
            const url = safeUrl(result.data);
            if (!url) throw new Error('Địa chỉ thanh toán không hợp lệ. Hãy liên hệ hỗ trợ.');
            location.assign(url);
            return;
        }
        if (type !== -1 && type !== 0) throw new Error('Phương thức thanh toán này chưa được hỗ trợ.');
        const qr = type === 0 ? await localQr(result.data) : null;
        modal(qr ? 'Quét mã thanh toán' : 'Đơn hàng đã được tiếp nhận', `
            ${qr ? `<img class="payment-qr" alt="Mã QR thanh toán" src="${qr}">` : ''}
            <p>Trạng thái · <strong data-state>${qr ? 'Chờ thanh toán' : 'Đang xử lý'}</strong></p>
            <button class="primary wide" data-check>Kiểm tra trạng thái</button>`);
        checkPayment(trade);
        if (!qr) dialog.querySelector('[data-check]').click();
    }
    async function orderDialog(trade) {
        const [order, methods] = await Promise.all([
            api('user/order/detail?trade_no=' + encodeURIComponent(trade)), api('user/order/getPaymentMethod')
        ]);
        const pending = Number(order.status) === 0;
        const paidByBalance = Number(order.total_amount) <= 0;
        const canPay = pending && (paidByBalance || methods.length);
        modal('Chi tiết đơn hàng', `<p class="break">Mã đơn · ${esc(trade)}</p>
            <dl class="summary">
                <div><dt>Gói cước</dt><dd>${esc(order.plan?.name || 'Nạp tiền')}</dd></div>
                <div><dt>Kỳ hạn</dt><dd>${esc(periods[order.period] || 'Một lần')}</dd></div>
                <div><dt>Trạng thái</dt><dd data-state>${states[order.status] || 'Chưa xác định'}</dd></div>
                ${order.balance_amount ? `<div><dt>Đã trừ từ số dư</dt><dd>${money(order.balance_amount)}</dd></div>` : ''}
                <div><dt>Còn phải trả</dt><dd>${money(order.total_amount)}</dd></div>
            </dl>
            ${pending && !paidByBalance ? (methods.length ? `<div class="field"><label for="method">Phương thức thanh toán</label>
                <select id="method">${methods.map(m => `<option value="${Number(m.id)}">${esc(m.name)}</option>`).join('')}</select>
                <small id="fee"></small></div>` : '<p>Chưa có cổng thanh toán. Vui lòng liên hệ quản trị viên hoặc hủy đơn để chọn gói khác.</p>') : ''}
            <div class="actions">${pending ? '<button class="secondary" data-cancel>Hủy đơn</button>' : ''}
                ${canPay ? `<button class="primary" data-pay>${paidByBalance ? 'Kích hoạt gói' : 'Thanh toán'}</button>` : '<button class="primary" data-check>Kiểm tra trạng thái</button>'}</div>`);
        const method = dialog.querySelector('#method');
        if (method) {
            method.onchange = () => {
                const m = methods.find(item => Number(item.id) === Number(method.value));
                const fee = Math.round(Number(m.handling_fee_fixed || 0) + order.total_amount * Number(m.handling_fee_percent || 0) / 100);
                dialog.querySelector('#fee').textContent = fee ? 'Phí thanh toán · ' + money(fee) : '';
            };
            method.onchange();
        }
        checkPayment(trade);
        button('[data-pay]', () => checkout(trade, method ? Number(method.value) : null));
        button('[data-cancel]', () => {
            modal('Hủy đơn hàng?', `<p>Đơn ${esc(trade)} sẽ được hủy. Số dư đã dùng cho đơn sẽ được hoàn lại.</p>
                <div class="actions"><button class="secondary" data-keep>Giữ đơn</button><button class="danger" data-drop>Hủy đơn</button></div>`);
            button('[data-keep]', () => orderDialog(trade));
            button('[data-drop]', async () => {
                await api('user/order/cancel', {trade_no:trade});
                dialog.close(); note('Đã hủy đơn hàng.'); navigate('orders');
            });
        });
    }
    if (page === 'orders') {
        const orders = await api('user/order/fetch');
        target.innerHTML = orders.length ? `<section class="card orders">
            ${orders.map((o, i) => `<button class="order-row" data-order="${i}">
                <span class="tile">${icon('bills',22)}</span>
                <span><strong>${esc(o.plan?.name || 'Nạp tiền')}</strong><small>${date(o.created_at)} · ${esc(periods[o.period] || 'Một lần')}</small></span>
                <span class="status ${Number(o.status) === 3 ? '' : 'muted'}">${states[o.status] || 'Chưa xác định'}</span>
                <strong>${money(o.total_amount)}</strong>${icon('chevron',18)}</button>`).join('')}
            </section>` : `<div class="empty card"><span class="tile">${icon('bills',24)}</span><h2>Chưa có đơn hàng</h2>
            <p>Đơn hàng sẽ xuất hiện tại đây sau khi bạn chọn gói.</p><a class="primary" href="#/plans">Xem gói cước</a></div>`;
        target.querySelectorAll('[data-order]').forEach(el => el.onclick = () => run(el, () => orderDialog(orders[el.dataset.order].trade_no)));
        return;
    }

    const plans = await api('user/plan/fetch');
    const canReset = ['ACTIVE', 'TRAFFIC_EXHAUSTED'].includes(sub.plan_status)
        && !!sub.plan && sub.plan.reset_price != null && Number(sub.transfer_enable) > 0;
    if ((sub.plan?.renew || canReset) && !plans.some(p => p.id === sub.plan.id)) plans.unshift(sub.plan);
    target.innerHTML = `<p class="page-lede">Chọn gói và kỳ hạn phù hợp với số thiết bị của bạn.</p>
        <div class="offers">${plans.map((p, i) => {
            const current = p.id === sub.plan?.id;
            const available = Object.keys(periods).filter(k => p[k] != null
                && (k === 'reset_price' ? current && canReset : !current || p.renew));
            if (current && canReset && sub.plan_status === 'TRAFFIC_EXHAUSTED' && available.includes('reset_price')) {
                available.splice(available.indexOf('reset_price'), 1);
                available.unshift('reset_price');
            }
            const soldOut = !current && p.capacity_limit != null && p.capacity_limit <= 0;
            const canOrder = !soldOut && available.length;
            const label = available[0] === 'reset_price' ? 'Đặt lại dung lượng' : current ? 'Gia hạn gói' : 'Chọn gói';
            return `<section class="card offer ${current ? 'current' : ''}" data-plan="${i}">
                <div class="row"><h2>${esc(p.name)}</h2>${current ? '<span class="status">Đang dùng</span>' : ''}</div>
                <div class="price">${available.length ? money(p[available[0]]) : 'Chưa mở bán'}</div>
                <select aria-label="Kỳ hạn gói ${esc(p.name)}" ${available.length ? '' : 'disabled'}>
                    ${available.map(k => `<option value="${k}">${periods[k]}</option>`).join('')}
                </select>
                <ul><li>${icon('data',18)} ${Number(p.transfer_enable)} GB dung lượng</li>
                    <li>${icon('devices',18)} ${Number(p.device_limit)>0 ? Number(p.device_limit) + ' thiết bị' : 'Không giới hạn thiết bị'}</li>
                    <li>${icon('shield',18)} ${p.speed_limit ? Number(p.speed_limit)+' Mbps' : 'Không giới hạn tốc độ'}</li></ul>
                <button class="${current ? 'primary' : 'secondary'} wide" ${canOrder ? '' : 'disabled'}>${soldOut ? 'Đã hết chỗ' : canOrder ? label : 'Chưa mở bán'} ${icon('arrow',17)}</button>
            </section>`;
        }).join('')}</div>${plans.length ? '' : '<div class="card empty"><h2>Chưa có gói đang mở bán</h2><p>Vui lòng quay lại sau hoặc liên hệ quản trị viên.</p></div>'}`;
    target.querySelectorAll('[data-plan]').forEach(card => {
        const plan = plans[card.dataset.plan];
        const period = card.querySelector('select');
        period.onchange = () => {
            card.querySelector('.price').textContent = money(plan[period.value]);
            card.querySelector('button').firstChild.textContent = period.value === 'reset_price' ? 'Đặt lại dung lượng ' :
                plan.id === sub.plan?.id ? 'Gia hạn gói ' : 'Chọn gói ';
        };
        card.querySelector('button').onclick = () => {
            const down = plan.device_limit > 0 && plan.device_limit < sub.device_count && period.value !== 'reset_price';
            modal('Xác nhận gói cước', `<dl class="summary">
                <div><dt>Gói cước</dt><dd>${esc(plan.name)}</dd></div><div><dt>Kỳ hạn</dt><dd>${periods[period.value]}</dd></div>
                <div><dt>Giá niêm yết</dt><dd>${money(plan[period.value])}</dd></div></dl>
                ${down ? `<p class="notice">Gói này chỉ cho phép ${Number(plan.device_limit)} thiết bị. Các máy vượt giới hạn sẽ ngừng kết nối.</p>` : ''}
                <div class="field"><label for="coupon">Mã giảm giá <small>(nếu có)</small></label>
                <div class="input"><input id="coupon" placeholder="Nhập mã giảm giá"></div></div>
                <p class="fine">Số dư khả dụng sẽ được tự động trừ khi tạo đơn. Bạn có thể hủy đơn chưa thanh toán để hoàn số dư.</p>
                <button class="primary wide" data-create>Tạo đơn hàng ${icon('arrow',18)}</button>`);
            button('[data-create]', async () => {
                const trade = await api('user/order/save', {
                    plan_id: plan.id, period: period.value, coupon_code: dialog.querySelector('#coupon').value.trim(),
                });
                await orderDialog(trade);
            });
        };
    });
}
