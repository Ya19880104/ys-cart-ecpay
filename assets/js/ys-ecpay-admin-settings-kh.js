(function () {
    'use strict';

    // The rebuilt settings view carries endpoint/nonce as data, never executable inline JS.
    function initializeServerInfo() {
        var output = document.getElementById('ys-ec-ecpay-server-ip');
        var button = document.getElementById('ys-ec-ecpay-refresh-ip');
        if (!output || !button) {
            return;
        }
        function load() {
            output.textContent = output.getAttribute('data-loading');
            var endpoint = typeof ysEcAdmin !== 'undefined' && ysEcAdmin.headlessRoot
                ? ysEcAdmin.headlessRoot + '/admin/server/info' : output.getAttribute('data-server-endpoint');
            var nonce = typeof ysEcAdmin !== 'undefined' && ysEcAdmin.restNonce
                ? ysEcAdmin.restNonce : output.getAttribute('data-server-nonce');
            fetch(endpoint, {
                headers: { 'X-WP-Nonce': nonce },
                credentials: 'same-origin'
            }).then(function (response) {
                return response.json();
            }).then(function (body) {
                output.textContent = body && body.data && body.data.ip
                    ? body.data.ip : output.getAttribute('data-failed');
            }).catch(function () {
                output.textContent = output.getAttribute('data-network-error');
            });
        }
        button.addEventListener('click', load);
        load();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeServerInfo, { once: true });
    } else {
        initializeServerInfo();
    }
}());
