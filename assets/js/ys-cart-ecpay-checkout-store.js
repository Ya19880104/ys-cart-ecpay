/**
 * 結帳頁：付款方式在貨到付款與其他方式之間改變時，當場把綠界門市卡改回未選，並在按鈕旁說明原因。
 *
 * 綠界電子地圖依「要不要代收」篩門市，兩種地圖選到的門市不通用，送出結帳時伺服器會要求重選
 * （EcpayStoreSelector::verify_selection()）。這裡讓顧客在改付款方式的當下就看到，不必等按下「確認下單」。
 * 信用卡、ATM、LINE Pay 之間互換不影響門市，不動；改回原本的付款方式、還沒重新選過，就把剛才那間還原。
 */
(function () {
    'use strict';

    var config = window.ysCartEcpayCheckoutStore || {};
    /** 選店回呼頁寫的紀錄：{ 門市憑證: { mode: 'Y'（代收）或 'N', at: 毫秒 } }。 */
    var MODES_KEY = 'ys_cart_ecpay_store_modes';
    var ACTIVE_CARD = '.ys-ec-shipping-card--active[data-provider="ecpay"][data-is-cvs="1"],'
        + '.ys-ec-shipping-card.ys-ec-card-active[data-provider="ecpay"][data-is-cvs="1"]';
    /** 物流方式 → { mode, payload }：付款方式改變後先收起來的門市。 */
    var setAside = {};
    var scheduled = false;

    function modeOf(token) {
        var mode = '';
        ['localStorage', 'sessionStorage'].forEach(function (name) {
            try {
                var entry = (JSON.parse(window[name].getItem(MODES_KEY) || '{}') || {})[token];
                if (!mode && entry && (entry.mode === 'Y' || entry.mode === 'N')) mode = entry.mode;
            } catch (e) {}
        });
        return mode;
    }

    /** 寫在「選擇門市」按鈕後面，和核心的選店通知用同一個位置；沒有文字＝只收掉這支寫的句子。 */
    function showNotice(card, message) {
        var button = card.querySelector('.ys-ec-select-store-btn');
        var host = button ? button.parentNode : null;
        if (!host) return;
        var notice = host.querySelector('.ys-ec-store-selector-notice');
        if (!message) {
            if (notice && (notice.textContent === config.toCollection || notice.textContent === config.toPrepaid)) {
                notice.textContent = '';
                notice.hidden = true;
            }
            return;
        }
        if (!notice) {
            notice = document.createElement('p');
            notice.className = 'ys-ec-store-selector-notice';
            notice.setAttribute('role', 'alert');
            host.insertBefore(notice, button.nextSibling || null);
        }
        notice.textContent = message;
        notice.hidden = false;
    }

    function fieldValue(card, selector) {
        var field = card.querySelector(selector);
        return field ? String(field.value || '') : '';
    }

    function check() {
        scheduled = false;
        var card = document.querySelector(ACTIVE_CARD);
        if (!card) return;
        var shippingId = card.dataset.shippingId || '';

        // 會員地址簿的門市：核心在付款方式改變時自己重新授權，不經電子地圖。
        var recipient = card.querySelector('.ys-ec-recipient-choice:checked');
        if (recipient && recipient.value !== 'new' && recipient.dataset.shippingProvider === 'ecpay') {
            delete setAside[shippingId];
            showNotice(card, '');
            return;
        }

        // 核心重新試算時會先取消勾選；還不知道要用哪一種付款方式，就不動門市。
        var payment = (card.closest('form') || document).querySelector('input[name="payment_method"]:checked');
        if (!payment) return;
        var mode = payment.value === config.codMethod && card.dataset.supportsCod === '1' ? 'Y' : 'N';

        var token = fieldValue(card, 'input.ys-ec-cvs-store-token');
        if (token) {
            delete setAside[shippingId];
            var selectedMode = modeOf(token);
            if (!selectedMode || selectedMode === mode) return;

            setAside[shippingId] = {
                mode: selectedMode,
                payload: {
                    shipping_id: shippingId,
                    store_id: fieldValue(card, 'input.ys-ec-cvs-store-id'),
                    store_name: fieldValue(card, 'input.ys-ec-cvs-store-name'),
                    store_address: fieldValue(card, 'input.ys-ec-cvs-store-addr'),
                    selection_token: token,
                    _timestamp: Number(card.querySelector('input.ys-ec-cvs-store-token').getAttribute('data-issued-at') || 0)
                }
            };
            window.ysEcClearCardStoreSelection(card);
            window.ysEcDeleteStoreByShipping(shippingId);
            showNotice(card, mode === 'Y' ? config.toCollection : config.toPrepaid);
            return;
        }

        var kept = setAside[shippingId];
        if (kept && kept.mode === mode) {
            delete setAside[shippingId];
            showNotice(card, '');
            window.ysEcApplySelectionPayload(kept.payload, Date.now());
        }
    }

    /** 核心在同一個事件裡可能連續改幾次勾選，等它做完再看結果。 */
    function schedule() {
        if (scheduled) return;
        scheduled = true;
        window.setTimeout(check, 0);
    }

    ['change', 'click', 'ys_ec_store_selected', 'ys-ec-checkout-review-updated'].forEach(function (name) {
        document.addEventListener(name, schedule);
    });
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', schedule);
    } else {
        schedule();
    }
})();
