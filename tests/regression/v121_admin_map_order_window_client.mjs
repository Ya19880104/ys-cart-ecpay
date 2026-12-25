// 後台訂單頁「重選超商」選完門市回來的那一頁（EcpayStoreSelector::render_order_page()）。
// 從外掛的 PHP 檔取出真的 script，PHP 印進去的值換成這裡給的；視窗、訂單頁與計時器是替身。
//   W1 YS CART 3.0.7 起：把門市和訂單編號交給訂單頁，等它回覆才寫完成並關掉
//   W2 三秒沒有回覆：請店家回訂單頁看目前的門市；晚一點才回覆照樣算完成
//   W3 別的視窗、別的網站回的不算
//   W4 找不到原本的訂單頁：寫沒有改成功，不送
//   W5 YS CART 3.0.6 以前的訂單頁不看訂單編號、也不回覆：原本那一頁已經換成別張訂單或別的網站時不送；還是同一張就照舊送完就關
// 用法：node --max-old-space-size=1024 tests/regression/v121_admin_map_order_window_client.mjs [PHP 檔路徑]
import fs from 'node:fs';
import vm from 'node:vm';

const file = process.argv[2] ?? new URL('../../src/Shipping/Ecpay/EcpayStoreSelector.php', import.meta.url);
const php = fs.readFileSync(file, 'utf8');
const body = php.split(/\bfunction\s+(?=render_order_page\()/)[1] ?? '';
const source = /<script>([\s\S]*?)<\/script>/.exec(body)?.[1] ?? '';
const SITE = 'https://shop.example';
const TEXT = {
	working: '處理中…',
	done: '門市選擇完成，正在關閉視窗...',
	notChanged: '門市沒有改成功，請回訂單頁再選一次。',
	noReply: '沒有收到訂單頁的回覆。請回訂單頁看目前的取貨門市；還沒有換的話，請再選一次。',
};
let pass = 0;
let fail = 0;
const check = (ok, label, diag) => {
	ok ? pass++ : fail++;
	console.log((ok ? 'PASS ' : 'FAIL ') + label + (ok ? '' : ' ' + JSON.stringify(diag)));
};

/** opener：null＝找不到；否則 { search, foreign, closed }。 */
function load({ replies = true, orderId = 57, opener = { search: '?page=ys-ec-orders&action=view&id=57' } } = {}) {
	const page = { sent: [], closed: 0, timers: [], missing: [] };
	const values = {
		'(int) $order_id': String(orderId),
		"$replies ? 'true' : 'false'": String(replies),
		'$json_data': JSON.stringify({ store_id: '123456', store_name: '台北門市', order_id: orderId }),
		'wp_json_encode( $done )': JSON.stringify(TEXT.done),
		'wp_json_encode( $not_changed )': JSON.stringify(TEXT.notChanged),
		'wp_json_encode( $no_reply )': JSON.stringify(TEXT.noReply),
		'wp_json_encode( home_url() )': JSON.stringify(SITE),
	};
	const script = source.replace(/<\?php echo (.*?);(?:\s*\/\/[^?]*)?\s*\?>/g, (all, expression) => {
		if (!(expression in values)) page.missing.push(expression);
		return values[expression] ?? 'null';
	});
	const line = { textContent: TEXT.working };
	let listener = () => {};
	page.orderPage = opener && {
		closed: opener.closed === true,
		postMessage: (data, origin) => page.sent.push([data, origin]),
		get location() {
			if (opener.foreign) throw new Error('SecurityError');
			return { search: opener.search };
		},
	};
	const window = {
		opener: page.orderPage,
		location: { origin: SITE },
		addEventListener: (name, callback) => { if (name === 'message') listener = callback; },
		close: () => { page.closed++; },
	};
	const setTimeout = (callback, wait) => page.timers.push({ callback, wait, on: true });
	const clearTimeout = (id) => { if (page.timers[id - 1]) page.timers[id - 1].on = false; };
	vm.runInNewContext(script, { window, document: { getElementById: (id) => (id === 'ys-ec-store-result' ? line : null) }, setTimeout, clearTimeout, URLSearchParams, console: { error() {} } });
	page.text = () => line.textContent;
	page.answer = (more = {}) => listener({ source: page.orderPage, origin: SITE, data: { action: 'ys_ec_store_received' }, ...more });
	/** 過 wait 毫秒。 */
	page.pass = (wait) => page.timers.filter((t) => t.on && t.wait <= wait).forEach((t) => { t.on = false; t.callback(); });
	return page;
}

check(source !== '' && load().missing.length === 0, 'W0 the script of the page is found, and every value PHP prints into it is known', [source.length, load().missing]);
if (source === '') {
	console.log(`RESULT pass=${pass} fail=${fail}`);
	process.exit(1);
}

let page = load();
const [message, origin] = page.sent[0] ?? [{}, ''];
check(page.sent.length === 1 && origin === SITE && message.action === 'ys_ec_store_selected' && message.provider === 'ecpay' && message.data?.store_id === '123456' && message.data?.order_id === 57
	&& page.text() === TEXT.working && page.closed === 0, 'W1 the store and the order number go to the order page, and the window waits', [page.sent, page.text(), page.closed]);
page.answer();
const said = page.text();
page.pass(3000);
check(said === TEXT.done && page.text() === TEXT.done && page.closed === 1, 'W1 once the order page answers it says done, then closes', [said, page.text(), page.closed]);

page = load();
page.pass(3000);
const alone = [page.text(), page.closed];
page.answer();
page.pass(1500);
check(alone[0] === TEXT.noReply && alone[1] === 0 && page.text() === TEXT.done && page.closed === 1, 'W2 without an answer it says where to look; an answer that comes later still counts', [alone, page.text(), page.closed]);

page = load();
page.answer({ source: {} });
page.answer({ origin: 'https://other.example' });
page.answer({ data: { action: 'ys_ec_store_selected' } });
page.answer({ data: null });
check(page.text() === TEXT.working && page.closed === 0, 'W3 an answer from another window or another site does not count', page.text());

for (const [label, options] of [['no order page', { opener: null }], ['the order page was closed', { opener: { search: '?id=57', closed: true } }]]) {
	for (const replies of [true, false]) {
		page = load({ ...options, replies });
		check(page.sent.length === 0 && page.text() === TEXT.notChanged && page.closed === 0, `W4 ${label} (${replies ? '3.0.7' : 'older'}): nothing is sent and it says so`, [page.sent, page.text(), page.closed]);
	}
}

page = load({ replies: false });
page.pass(600);
check(page.sent.length === 1 && page.sent[0][0].data.order_id === 57 && page.closed === 1, 'W5 older YS CART, still the same order: sent and closed, as before', [page.sent, page.closed]);
for (const [label, opener] of [['another order', { search: '?page=ys-ec-orders&action=view&id=58' }], ['the list of orders', { search: '?page=ys-ec-orders' }], ['another site', { foreign: true }]]) {
	page = load({ replies: false, opener });
	check(page.sent.length === 0 && page.closed === 0 && page.text() === TEXT.notChanged, `W5 older YS CART, the page is now ${label}: the store is not handed over`, [page.sent, page.closed, page.text()]);
}
page = load({ replies: false, orderId: 0 });
page.pass(600);
check(page.sent.length === 1 && page.closed === 1, 'W5 when the order is not known the store is handed over as before', [page.sent, page.closed]);

console.log(`RESULT pass=${pass} fail=${fail}`);
process.exit(fail > 0 ? 1 : 0);
