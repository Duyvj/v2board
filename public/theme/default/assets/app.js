// Customer-side compatibility for the Android app. Management lives in the admin bundle.
(function () {
    'use strict';
    const token = () => localStorage.getItem('authorization');
    const aliases = {plans:'plan', orders:'order', account:'profile', forgot:'forgetpassword', devices:'ticket'};
    const alias = path => Object.prototype.hasOwnProperty.call(aliases, path) ? aliases[path] : path;
    if (!localStorage.getItem('umi_locale')) localStorage.setItem('umi_locale', 'vi-VN');

    // Older builds link to /devices on a full account. Send those users to support.
    const [path, query] = location.hash.replace(/^#\/?/, '').split('?');
    let route = alias(path);
    const params = new URLSearchParams(query);
    if (route === 'login' && params.has('redirect')) {
        params.set('redirect', alias(params.get('redirect')));
    }
    if ((path === 'devices' || path === 'plans') && !token()) {
        params.set('redirect', route);
        route = 'login';
    }
    if (route !== path || (path === 'login' && params.has('redirect'))) {
        const suffix = params.toString();
        const hash = '#/' + route + (suffix ? '?' + suffix : '');
        if (hash !== location.hash) history.replaceState(history.state, '', hash);
    }

    function downloadUrl(value) {
        if (!value) return '';
        try {
            const url = new URL(value, location.origin);
            if (url.protocol === 'https:' || url.origin === location.origin) return url.href;
        } catch {}
        return '';
    }

    function logout() {
        const session = token();
        if (session) fetch('/api/v1/user/logout', {
            method:'POST', headers:{Authorization:session, Accept:'application/json'}, keepalive:true,
        }).catch(() => {});
    }

    window.v2boardApp = {
        apk:downloadUrl(document.currentScript.dataset.apk), logout,
        count:profile => 'Đã liên kết ' + (profile.device_count ?? 0) + '/' + (profile.device_limit ?? '∞') + ' thiết bị',
    };
})();
