// Optional device page for the default V2Board theme. Use its existing React,
// menu, layout, confirmation dialog and session, including on mobile.
(function () {
    'use strict';
    const settings = document.currentScript.dataset;
    const demo = settings.demo === '1';
    const token = () => localStorage.getItem('authorization');
    const validPath = value => typeof value === 'string' && /^[\w-]+$/.test(value);
    const aliases = {plans:'plan', orders:'order', account:'profile', forgot:'forgetpassword'};
    const alias = path => Object.prototype.hasOwnProperty.call(aliases, path) ? aliases[path] : path;
    // Pick V2Board's bundled Vietnamese translation on the first visit.
    // A language chosen from the stock selector always takes precedence.
    if (!localStorage.getItem('umi_locale')) localStorage.setItem('umi_locale', 'vi-VN');

    // Existing Android builds use these links. Normalize before Umi reads the hash.
    function appLink() {
        const [path, query] = location.hash.replace(/^#\/?/, '').split('?');
        if (!path) return;
        let route = alias(path);
        const params = new URLSearchParams(query);
        if (route === 'login' && params.has('redirect')) {
            params.set('redirect', alias(params.get('redirect')));
        }
        if (path === 'account' && params.has('alerts')) route = 'devices';
        if ((route === 'devices' || path === 'plans') && !token()) {
            params.set('redirect', route);
            route = 'login';
        }
        if (route === path && !(path === 'login' && params.has('redirect'))) return;
        const suffix = params.toString();
        const hash = '#/' + route + (suffix ? '?' + suffix : '');
        if (hash !== location.hash) history.replaceState(history.state, '', hash);
    }
    appLink();

    function downloadUrl() {
        if (!settings.apk) return '';
        try {
            const url = new URL(settings.apk, location.origin);
            if (url.protocol === 'https:' || url.origin === location.origin) return url.href;
        } catch {}
        return '';
    }
    const apk = downloadUrl();
    const date = timestamp => timestamp ? new Date(timestamp * 1000).toLocaleString('vi-VN', {
        hour:'2-digit', minute:'2-digit', day:'2-digit', month:'2-digit', year:'numeric',
    }) : '—';
    const count = profile => 'Đã liên kết ' + (profile.device_count ?? 0) + '/' + (profile.device_limit ?? '∞') + ' thiết bị';

    async function request(path, body, signal) {
        const session = token();
        if (!session) throw new Error('Vui lòng đăng nhập lại.');
        const headers = {Accept:'application/json', Authorization:session, 'Content-Language':'vi-VN'};
        if (body) headers['Content-Type'] = 'application/json';
        const response = await fetch('/api/v1/' + path, {
            method:body ? 'POST' : 'GET', headers, signal, cache:'no-store',
            body:body ? JSON.stringify(body) : undefined, credentials:'same-origin',
        });
        if (session !== token()) throw new Error('Phiên đăng nhập đã thay đổi.');
        if (response.status === 401) {
            localStorage.removeItem('authorization');
            location.replace('/#/login?redirect=devices');
        }
        const json = await response.json().catch(() => null);
        if (!response.ok || !json) {
            throw new Error(json?.message || 'Không thể tải dữ liệu. Vui lòng thử lại.');
        }
        return json;
    }

    function logout() {
        const session = token();
        if (session) fetch('/api/v1/user/logout', {
            method:'POST', headers:{Authorization:session, Accept:'application/json'}, keepalive:true,
        }).catch(() => {});
    }

    function install(React, Layout, connect, Modal, message) {
        const {createElement:h, useState, useEffect, useRef} = React;
        const icon = name => h('i', {className:'si si-' + name, 'aria-hidden':true});
        const button = (text, click, kind = 'secondary', disabled = false) => h('button', {
            type:'button', className:'btn btn-sm btn-' + kind, onClick:click, disabled,
        }, text);
        const block = (title, tools, ...children) => h('section', {className:'block block-rounded'},
            h('div', {className:'block-header block-header-default flex-wrap'},
                h('h3', {className:'block-title'}, title), tools && h('div', {className:'block-options'}, tools)),
            h('div', {className:'block-content pb-3'}, ...children));
        const note = (text, type = 'info') => h('div', {className:'alert alert-' + type, role:'status'}, text);
        const row = (id, body, actions) => h('div', {
            key:id, className:'d-flex flex-wrap align-items-center justify-content-between border-top py-2',
        }, h('div', {className:'py-1 pr-2 text-break', style:{minWidth:0, overflowWrap:'anywhere'}}, body),
        h('div', {className:'py-1'}, actions));

        function useData(path, revision, poll = false) {
            const [state, set] = useState({});
            useEffect(() => {
                if (!path) return;
                const controller = new AbortController();
                let busy = false;
                const load = async () => {
                    if (busy || controller.signal.aborted) return;
                    busy = true;
                    try {
                        const data = await request(path, null, controller.signal);
                        if (!controller.signal.aborted) set({path, data});
                    } catch (error) {
                        if (!controller.signal.aborted) set({path, error:error.message});
                    } finally { busy = false; }
                };
                const refresh = () => { if (!document.hidden) load(); };
                load();
                const timer = poll && setInterval(refresh, 60000);
                if (poll) document.addEventListener('visibilitychange', refresh);
                return () => {
                    controller.abort();
                    clearInterval(timer);
                    document.removeEventListener('visibilitychange', refresh);
                };
            }, [path, revision, poll]);
            return state.path === path ? state : {};
        }

        function Banner({path}) {
            const {data} = useData(validPath(path) ? path + '/user/deviceAlerts' : '', 0, true);
            if (!data?.enabled || !data.total) return null;
            return note(h('a', {className:'alert-link', href:'#/devices?alerts=1'},
                data.active_count ? data.active_count + ' UUID đang hoạt động từ nhiều IP' :
                    data.total + ' UUID có cảnh báo trong 24 giờ qua',
                demo ? ' · Mô phỏng' : '', ' · Xem cảnh báo'), 'warning');
        }

        function Shortcut() {
            return h('div', {className:'v2board-shortcuts-item', role:'link', tabIndex:0,
                onClick:() => { location.hash = '/devices'; },
                onKeyDown:e => { if (e.key === 'Enter') location.hash = '/devices'; }},
                h('div', null, 'Quản lý thiết bị'),
                h('div', {className:'description'}, apk ? 'Tải ứng dụng Android và quản lý máy đã liên kết' : 'Xem hoặc gỡ máy đã liên kết với ứng dụng'),
                h('i', {className:'nav-main-link-icon si si-screen-smartphone', style:{float:'right'}}));
        }

        function deviceList(result, remove) {
            return h('div', null,
                h('p', {className:'font-w600'}, count({device_count:result.data.length, device_limit:result.device_limit})),
                result.data.length ? result.data.map(d => row(d.id, [
                    h('strong', {key:'name'}, d.name || 'Thiết bị ' + d.slot),
                    h('div', {key:'login', className:'font-size-sm text-muted'},
                        '#' + d.id + ' · Đăng nhập gần nhất · ' + date(d.last_login_at)),
                    !d.within_limit && h('span', {key:'limit', className:'badge badge-warning'}, 'Vượt giới hạn'),
                ], button('Gỡ thiết bị', () => remove(d, result.account), 'outline-danger'))) :
                    h('p', {className:'text-muted mb-0'}, 'Chưa có máy nào được liên kết. Đăng nhập trên app để thêm máy.'));
        }

        function Alerts({path, revision, inspect, remove}) {
            const [page, setPage] = useState(1);
            const [reload, setReload] = useState(0);
            const target = useRef(null);
            const {data, error} = useData(path + '/user/deviceAlerts?page=' + page, revision + reload, true);
            useEffect(() => {
                if (location.hash.includes('alerts=1')) target.current?.scrollIntoView({block:'start'});
            }, []);
            const refresh = button('Làm mới', () => setReload(v => v + 1));
            function status() {
                if (demo) return 'Dữ liệu mô phỏng trên Windows. Bản thử không nhận lưu lượng VPN.';
                if (!data.running) return 'Chưa có lượt kiểm tra gần đây. Hãy kiểm tra lịch chạy của V2Board.';
                if (!data.reporting_nodes) return 'Chưa nhận được báo cáo gần đây từ node.' +
                    (data.last_report_at ? ' Lần cuối · ' + date(data.last_report_at) : '');
                return data.reporting_nodes + ' node gửi báo cáo · ' + data.observed_devices +
                    ' thiết bị có IP · Kiểm tra lúc ' + date(data.scanned_at);
            }
            function entry(d) {
                const nodes = d.nodes.map(node => node.toUpperCase().replace(':', ' #')).join(', ');
                return row(d.id, [
                    h('div', {key:'device'}, h('strong', null, d.name || 'Thiết bị ' + d.slot), ' ',
                        h('span', {className:'badge badge-' + (d.active ? 'warning' : 'secondary')}, d.active ? 'Đang ghi nhận' : 'Đã ghi nhận')),
                    h('div', {key:'account'}, d.email + ' · #' + d.id),
                    h('div', {key:'sources'}, d.ip_count + ' IP trong ' + Math.floor((d.last_seen_at - d.since) / 60) +
                        ' phút · ' + nodes + (d.mixed_family ? ' · IPv4 và IPv6' : '')),
                    h('small', {key:'last', className:'text-muted'}, 'Gần nhất · ' + date(d.last_seen_at)),
                ], h('div', null, button('Xem tài khoản', () => inspect(d.email), 'link'),
                    button('Gỡ thiết bị', () => remove(d, {id:d.user_id, email:d.email}), 'outline-danger')));
            }
            return h('div', {ref:target, style:{scrollMarginTop:'80px'}}, block('Cảnh báo dùng chung UUID', refresh,
                error ? note(error, 'danger') : !data ? 'Đang tải…' : !data.enabled ? 'Đã tắt cảnh báo trong cấu hình máy chủ.' :
                h(React.Fragment, null, h('p', {className:'text-muted font-size-sm'}, status()),
                    note('Từ 2 IP cùng hoạt động trong ít nhất 2 phút, mỗi IP có tối thiểu 3 báo cáo. Một máy dùng hai mạng hoặc cả IPv4 và IPv6 có thể gây báo nhầm. Hệ thống không tự khóa.', 'warning'),
                    h('p', {className:'font-w600'}, data.total ? data.active_count + ' đang ghi nhận · ' + data.total +
                        ' trong 24 giờ qua' : 'Chưa có cảnh báo trong 24 giờ qua.'),
                    data.data.map(entry),
                    data.pages > 1 && h('div', {className:'d-flex align-items-center justify-content-between mt-3'},
                        button('Trước', () => setPage(data.page - 1), 'secondary', data.page === 1),
                        'Trang ' + data.page + ' / ' + data.pages,
                        button('Sau', () => setPage(data.page + 1), 'secondary', data.page === data.pages)))));
        }

        function Page(props) {
            const {email, admin_path:path} = props.profile;
            const [revision, setRevision] = useState(0);
            const [query, setQuery] = useState('');
            const [lookup, setLookup] = useState({});
            const counter = useRef(0);
            const search = useRef(null);
            const admin = validPath(path);
            const {data, error} = useData('user/devices', revision);
            const reload = () => setRevision(v => v + 1);
            useEffect(() => () => { counter.current++; }, []);
            async function inspect(address) {
                const id = ++counter.current;
                setQuery(address);
                setLookup({busy:true});
                search.current?.scrollIntoView({block:'center'});
                try {
                    const result = await request(path + '/user/devices', {email:address});
                    if (id === counter.current) setLookup({result});
                } catch (err) {
                    if (id === counter.current) setLookup({error:err.message});
                }
            }
            function remove(device, account) {
                const name = device.name || 'Thiết bị ' + device.slot;
                const owner = account?.email || email;
                Modal.confirm({
                    title:'Gỡ thiết bị?',
                    content:h('div', null, h('p', {style:{overflowWrap:'anywhere'}}, name + ' · #' + device.id + ' · ' + owner),
                        'Máy này sẽ bị đăng xuất. UUID và mọi bản sao sẽ mất quyền kết nối sau khi node đồng bộ. Các máy có UUID khác vẫn được giữ.'),
                    okText:'Gỡ thiết bị', okType:'danger', cancelText:'Giữ lại',
                    async onOk() {
                        try {
                            await request((account ? path + '/' : '') + 'user/devices/remove',
                                {device_id:device.id, ...(account && {user_id:account.id})});
                            reload();
                            if (lookup.result?.account.email === owner) inspect(owner);
                            message.success('Đã gỡ thiết bị.');
                        } catch (err) { message.error(err.message); }
                    },
                });
            }
            return h(Layout, {...props, title:'Thiết bị'},
                h('main', {id:'main-container'}, h('div', {className:'content content-full'},
                    block('Thiết bị đã liên kết', button('Làm mới', reload),
                        error ? note(error,'danger') : data ? deviceList(data, remove) : 'Đang tải…',
                        h('div', {className:'border-top pt-3 mt-3'},
                            h('p', {className:'mb-2 text-break'}, 'Địa chỉ máy chủ trên ứng dụng · ', h('strong', null, location.origin)),
                            apk && h('a', {className:'btn btn-primary btn-sm', href:apk, download:true, rel:'noopener'}, icon('cloud-download'), ' Tải app Android'))),
                    admin && h('div', {ref:search}, block('Quản trị thiết bị',
                        !demo && h('a', {href:'/' + path, target:'_blank', rel:'noopener'}, 'Mở V2Board'),
                        h('form', {onSubmit:e => { e.preventDefault(); inspect(query.trim()); }},
                            h('label', {htmlFor:'device-email'}, 'Email của khách hàng'),
                            h('div', {className:'input-group mb-3'},
                                h('input', {id:'device-email', className:'form-control', type:'email', value:query, required:true,
                                    maxLength:64, autoComplete:'off', placeholder:'khach@example.org',
                                    onChange:e => { counter.current++; setQuery(e.target.value); setLookup({}); }}),
                                h('div', {className:'input-group-append'}, h('button', {type:'submit', className:'btn btn-primary', disabled:lookup.busy}, 'Tra cứu')))),
                        lookup.error && note(lookup.error,'danger'), lookup.result && deviceList(lookup.result, remove))),
                    admin && h(Alerts, {path, revision, inspect, remove}))));
        }
        Object.assign(window.v2boardDevices, {Banner, Shortcut});
        return connect(state => ({profile:state.user.userInfo}))(Page);
    }
    window.v2boardDevices = {install, count, logout};
})();
