'use strict';

/**
 * 結帳頁：付款方式在貨到付款與其他方式之間改變時，綠界門市卡當場變回未選，按鈕旁寫出原因；改回原本的付款方式就還原。
 *
 * 真的：核心的 ys-ec-store-selector.js（門市卡、暫存、憑證期限）、本外掛的結帳頁腳本、選店回呼頁裡的腳本。
 * 替身：核心測試用的小型 DOM；卡片的標記照核心 templates/checkout/shipping-cards.php。
 *
 * Run: YS_CORE_SOURCE_ROOT=<核心> node --max-old-space-size=1024 tests/regression/v116_store_selection_payment_switch_client.js
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..', '..');
const core = process.env.YS_CORE_SOURCE_ROOT || '';
if (!core || !fs.existsSync(path.join(core, 'assets/js/ys-ec-store-selector.js'))) {
    process.stderr.write('HARNESS YS_CORE_SOURCE_ROOT must name a Core source tree\n');
    process.exit(2);
}
const { Node, makeDocument, makeWindow, Event, CustomEvent, flush } = require(path.join(core, 'tests/Support/mini-dom.js'));
// 小型 DOM 沒有 nextSibling；提示要排在按鈕後面，補上才驗得到位置。
Object.defineProperty(Node.prototype, 'nextSibling', {
    get() { return this.parentNode ? this.parentNode.children[this.parentNode.children.indexOf(this) + 1] || null : null; },
});

const TO_COLLECTION = '付款方式改成貨到付款，請重新選擇門市。';
const TO_PREPAID = '付款方式從貨到付款改成其他方式，請重新選擇門市。';
const STORE_KEY = 'ys_ec_selected_store_by_shipping';
const UNIMART = 'ys_ec_ecpay_ship_unimart_c2c';
const FAMI = 'ys_ec_ecpay_ship_family_c2c';

let pass = 0;
let fail = 0;
function check(label, ok, detail) {
    if (ok) { pass += 1; process.stdout.write('PASS ' + label + '\n'); return; }
    fail += 1;
    process.stdout.write('FAIL ' + label + (detail === undefined ? '' : ' ' + JSON.stringify(detail)) + '\n');
}

const read = (base, file) => {
    const full = path.join(base, file);
    return fs.existsSync(full) ? fs.readFileSync(full, 'utf8') : '';
};
const coreScript = read(core, 'assets/js/ys-ec-store-selector.js');
const addonScript = read(root, 'assets/js/ys-cart-ecpay-checkout-store.js');
check('結帳頁腳本存在', addonScript !== '');

/** 選店回呼頁給結帳用的那一段腳本，把 PHP 印出的兩個值換成測試資料。 */
function callbackScript(payload) {
    const source = read(root, 'src/Shipping/Ecpay/EcpayStoreSelector.php');
    const start = source.lastIndexOf('(function () {');
    const script = source.slice(start, source.indexOf('</script>', start));
    return script
        .replace(/<\?php echo \$json_data;[\s\S]*?\?>/, JSON.stringify(payload))
        .replace(/<\?php echo wp_json_encode\( \$checkout_url \); \?>/, '"https://shop.invalid/checkout/"');
}

function makeStorage(broken) {
    const map = new Map();
    const guard = () => { if (broken) throw new Error('storage is blocked'); };
    return {
        map,
        getItem(key) { guard(); return map.has(key) ? map.get(key) : null; },
        setItem(key, value) { guard(); map.set(key, String(value)); },
        removeItem(key) { guard(); map.delete(key); },
    };
}

function cvsCard(id, provider, active, saved) {
    return '<label class="ys-ec-shipping-card' + (active ? ' ys-ec-shipping-card--active' : '') + '" data-shipping-id="' + id + '" data-is-cvs="1" data-supports-cod="1" data-provider="' + provider + '">'
        + '<input type="radio" name="shipping_method" value="' + id + '"' + (active ? ' checked="checked"' : '') + ' class="ys-ec-shipping-card__radio">'
        + '<div class="ys-ec-shipping-card__expand">'
        + (saved ? '<input type="radio" name="recipient_choice_' + id + '" value="saved_7" class="ys-ec-recipient-choice" data-shipping-provider="ecpay">'
            + '<input type="radio" name="recipient_choice_' + id + '" value="new" class="ys-ec-recipient-choice" checked="checked">' : '')
        + '<div class="ys-ec-shipping-card__cvs-section">'
        + '<button type="button" class="ys-ec-select-store-btn" data-shipping-id="' + id + '" data-provider="' + provider + '">選擇門市</button>'
        + '<div class="ys-ec-cvs-store-info" id="ys-ec-store-info-' + id + '" style="display:none;"><strong class="ys-ec-cvs-store-name"></strong><span class="ys-ec-cvs-store-address"></span></div>'
        + '<input type="hidden" class="ys-ec-cvs-store-id" value=""><input type="hidden" class="ys-ec-cvs-store-name" value="">'
        + '<input type="hidden" class="ys-ec-cvs-store-addr" value=""><input type="hidden" class="ys-ec-cvs-store-token" value="">'
        + '</div></div></label>';
}

const BODY = '<form id="ys-ec-checkout-form">'
    + '<input type="hidden" id="ys-ec-selected-shipping" value="' + UNIMART + '">'
    + '<input type="hidden" id="ys-ec-cvs-store-id" value=""><input type="hidden" id="ys-ec-cvs-store-name" value=""><input type="hidden" id="ys-ec-cvs-store-address" value="">'
    + '<input type="hidden" id="ys-ec-store-selection-token" name="ecpay_store_token" value="">'
    + cvsCard(UNIMART, 'ecpay', true, true) + cvsCard(FAMI, 'ecpay', false, false) + cvsCard('ys_ec_payuni_ship_711', 'payuni', false, false)
    + '<input type="radio" name="payment_method" value="ys_ec_ecpay_credit">'
    + '<input type="radio" name="payment_method" value="ys_ec_ecpay_atm">'
    + '<input type="radio" name="payment_method" value="ys_ec_cod"></form>';

const storePayload = (token, mode, extra) => Object.assign({
    store_id: '991122', store_name: '測試門市', store_address: '測試門市地址', shipping_id: UNIMART, collection_mode: mode, selection_token: token,
}, extra || {});

/** 開一次結帳頁。storages 可以帶上一頁留下的內容（選店回呼頁寫的、或重新整理前的）。 */
async function openCheckout(options) {
    const settings = Object.assign({ payment: 'ys_ec_ecpay_credit', selections: [], local: makeStorage(false), session: makeStorage(false) }, options || {});
    const document = makeDocument(BODY);
    const window = makeWindow(document, {
        localStorage: settings.local, sessionStorage: settings.session, CustomEvent, setInterval() { return 1; }, clearInterval() {},
        location: { href: 'https://shop.invalid/checkout/', origin: 'https://shop.invalid', pathname: '/checkout/', search: '', hash: '', hostname: 'shop.invalid', replace() {} },
        ysEcStoreSelector: { homeUrl: 'https://shop.invalid' },
        ysCartEcpayCheckoutStore: { codMethod: 'ys_ec_cod', toCollection: TO_COLLECTION, toPrepaid: TO_PREPAID },
        console: { log() {}, error() {}, warn() {} },
    });
    document.cookie = '';
    vm.createContext(window);
    settings.selections.forEach((payload) => vm.runInContext(callbackScript(payload), window));
    document.querySelector('input[name="payment_method"][value="' + settings.payment + '"]').checked = true;
    vm.runInContext(coreScript, window);
    vm.runInContext(addonScript, window);
    await flush();

    const page = {
        document, window, local: settings.local, session: settings.session,
        card: (id) => document.querySelector('.ys-ec-shipping-card[data-shipping-id="' + (id || UNIMART) + '"]'),
        async pay(value) {
            document.querySelectorAll('input[name="payment_method"]').forEach((radio) => { radio.checked = radio.value === value; });
            const target = document.querySelector('input[name="payment_method"][value="' + (value || 'ys_ec_cod') + '"]');
            target.dispatchEvent(new Event('change', { bubbles: true }));
            await flush();
        },
        async pickCard(id) {
            document.querySelectorAll('input[name="shipping_method"]').forEach((radio) => { radio.checked = false; });
            page.card(id).dispatchEvent(new Event('click', { bubbles: true }));
            await flush();
        },
        state(id) {
            const card = page.card(id);
            const notice = card.querySelector('.ys-ec-store-selector-notice');
            return {
                store: card.querySelector('input.ys-ec-cvs-store-id').value,
                token: card.querySelector('input.ys-ec-cvs-store-token').value,
                shown: card.querySelector('.ys-ec-cvs-store-info').style.display !== 'none',
                button: card.querySelector('.ys-ec-select-store-btn').style.display !== 'none',
                notice: notice && !notice.hidden ? notice.textContent : '',
                sent: document.getElementById('ys-ec-cvs-store-id').value + '|' + document.getElementById('ys-ec-store-selection-token').value,
                kept: !!JSON.parse(settings.local.map.get(STORE_KEY) || '{}')[id || UNIMART],
            };
        },
    };
    return page;
}

const same = (actual, expected) => Object.keys(expected).every((key) => actual[key] === expected[key]);
const selected = (token) => ({ store: '991122', token, shown: true, button: false, notice: '', sent: '991122|' + token });
const cleared = (notice) => ({ store: '', token: '', shown: false, button: true, notice, sent: '|', kept: false });

(async () => {
    // 信用卡選的門市：換成 ATM 不動，換成貨到付款當場清掉並寫出原因，換回來就還原。
    let page = await openCheckout({ selections: [storePayload('tokenN', 'N')] });
    check('選完門市回結帳頁：門市卡是已選', same(page.state(), selected('tokenN')), page.state());
    await page.pay('ys_ec_ecpay_atm');
    check('信用卡換成 ATM：門市卡不變、沒有提示', same(page.state(), selected('tokenN')), page.state());
    await page.pay('ys_ec_cod');
    check('換成貨到付款：門市卡當場變回未選，按鈕旁寫出原因', same(page.state(), cleared(TO_COLLECTION)), page.state());
    const button = page.card().querySelector('.ys-ec-select-store-btn');
    const notice = page.card().querySelector('.ys-ec-store-selector-notice');
    check('提示接在「選擇門市」按鈕後面，會被朗讀', !!notice && notice.getAttribute('role') === 'alert'
        && button.parentNode.children.indexOf(notice) === button.parentNode.children.indexOf(button) + 1);
    await page.pay('ys_ec_ecpay_atm');
    check('換回不代收的付款方式：剛才的門市還原、提示收掉', same(page.state(), selected('tokenN')) && page.state().kept, page.state());

    // 試算時核心會先取消貨到付款的勾選：沒有勾選任何付款方式時不動門市卡。
    page = await openCheckout({ selections: [storePayload('tokenY', 'Y')], payment: 'ys_ec_cod' });
    check('貨到付款選的門市：已選、沒有提示', same(page.state(), selected('tokenY')), page.state());
    await page.pay('');
    check('沒有勾選任何付款方式：門市卡不動', same(page.state(), selected('tokenY')), page.state());
    await page.pay('ys_ec_ecpay_credit');
    check('從貨到付款改成信用卡：清掉，寫的是反過來的那一句', same(page.state(), cleared(TO_PREPAID)), page.state());

    // 重新選了門市：提示收掉；之後改回原本的付款方式，不會把舊的那一間換回來。
    vm.runInContext('window.ysEcApplySelectionPayload(' + JSON.stringify(storePayload('tokenNew', 'N', { store_id: '445566', _timestamp: Date.now() })) + ', Date.now())', page.window);
    await flush();
    check('重新選了門市：新的門市已選、提示收掉', page.state().store === '445566' && page.state().notice === '', page.state());
    await page.pay('ys_ec_cod');
    check('新門市查不到是哪一種前提選的：不動，由送出時的檢查處理', page.state().store === '445566' && page.state().notice === '', page.state());

    // 重新整理：門市由暫存還原、付款方式不同時，一樣要清掉。
    const shared = { local: makeStorage(false), session: makeStorage(false) };
    page = await openCheckout(Object.assign({ selections: [storePayload('tokenN', 'N')] }, shared));
    page = await openCheckout(Object.assign({ payment: 'ys_ec_cod' }, shared));
    check('重新整理後付款方式是貨到付款：還原的門市也清掉', same(page.state(), cleared(TO_COLLECTION)), page.state());

    // 兩張綠界門市卡各自判斷：切過去的那一張當下才檢查。
    page = await openCheckout({ selections: [storePayload('tokenN', 'N')] });
    vm.runInContext(callbackScript(storePayload('tokenF', 'N', { shipping_id: FAMI, store_id: '778899' })), page.window);
    vm.runInContext('window.YsEcStoreSelectorHelpers.init()', page.window);
    await flush();
    check('第二張卡也選好門市', page.state(FAMI).store === '778899' && page.state().store === '991122', [page.state(FAMI), page.state()]);
    await page.pay('ys_ec_cod');
    check('只處理目前選中的那一張', page.state(FAMI).notice === TO_COLLECTION && page.state().store === '991122', [page.state(FAMI), page.state()]);
    await page.pickCard(UNIMART);
    check('切到另一張時才檢查它', same(page.state(), { store: '', token: '', notice: TO_COLLECTION }), page.state());

    // 會員地址簿的門市由核心重新授權：不動卡片，並收掉先前的提示。
    page = await openCheckout({ selections: [storePayload('tokenN', 'N')] });
    await page.pay('ys_ec_cod');
    const choices = page.card().querySelectorAll('.ys-ec-recipient-choice');
    choices[0].checked = true;
    choices[1].checked = false;
    page.card().querySelector('input.ys-ec-cvs-store-id').value = '222333';
    page.card().querySelector('input.ys-ec-cvs-store-token').value = 'tokenSaved';
    choices[0].dispatchEvent(new Event('change', { bubbles: true }));
    await flush();
    check('改用地址簿的門市：卡片不動、提示收掉', same(page.state(), { store: '222333', token: 'tokenSaved', notice: '' }), page.state());
    await page.pay('ys_ec_ecpay_credit');
    check('地址簿的門市不會被先前那一間蓋掉', page.state().store === '222333', page.state());

    // 其他物流的門市卡不碰。
    page = await openCheckout();
    vm.runInContext('window.ysEcApplySelectionPayload({store_id:"1",store_name:"n",shipping_id:"ys_ec_payuni_ship_711",_timestamp:Date.now()}, Date.now())', page.window);
    await flush();
    await page.pay('ys_ec_cod');
    check('不是綠界的門市卡不動', page.state('ys_ec_payuni_ship_711').store === '1' && page.state('ys_ec_payuni_ship_711').notice === '', page.state('ys_ec_payuni_ship_711'));

    // 憑證在等待期間過期：不還原，提示也不留著。
    page = await openCheckout({ selections: [storePayload('tokenN', 'N')] });
    await page.pay('ys_ec_cod');
    page.window.Date = class extends Date { static now() { return Date.now() + 29 * 60 * 1000; } };
    await page.pay('ys_ec_ecpay_credit');
    check('過期的門市不還原、提示收掉，要重新選擇', same(page.state(), { store: '', token: '', button: true, notice: '' }), page.state());

    // 選店回呼頁：記下這次選店的前提，清掉超過 30 分鐘的舊紀錄；localStorage 不能用時改寫 sessionStorage。
    const old = makeStorage(false);
    old.map.set('ys_cart_ecpay_store_modes', JSON.stringify({ stale: { mode: 'Y', at: Date.now() - 31 * 60 * 1000 }, fresh: { mode: 'Y', at: Date.now() - 60 * 1000 } }));
    await openCheckout({ selections: [storePayload('tokenN', 'N')], local: old });
    const modes = JSON.parse(old.map.get('ys_cart_ecpay_store_modes'));
    check('回呼頁記下前提，清掉過期的紀錄', !modes.stale && modes.fresh && modes.fresh.mode === 'Y' && modes.tokenN && modes.tokenN.mode === 'N', modes);
    page = await openCheckout({ selections: [storePayload('tokenN', 'N')], local: makeStorage(true) });
    check('localStorage 不能用：門市照樣帶回來', page.state().store === '991122', page.state());
    await page.pay('ys_ec_cod');
    check('localStorage 不能用：付款方式改變照樣清掉並提示', same(page.state(), cleared(TO_COLLECTION)), page.state());

    process.stdout.write('RESULT ' + pass + ' PASS / ' + fail + ' FAIL\n');
    process.exit(fail > 0 ? 1 : 0);
})().catch((error) => {
    process.stdout.write('FAIL harness ' + (error && error.stack) + '\n');
    process.exit(1);
});
