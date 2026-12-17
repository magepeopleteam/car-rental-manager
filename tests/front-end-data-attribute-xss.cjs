/**
 * Car Rental Manager: front-end data-* attribute values stay plain text.
 *
 * Post content from any author who can write posts may contain elements with the plugin's
 * class names and data-* attributes, and WordPress keeps entity-encoded markup inside attribute
 * values. The front-end scripts must treat every such value as text: never pass it to .html(),
 * .append() or jQuery(), and only initialise Select2 on real <select> elements.
 *
 * The real front-end scripts are loaded into jsdom. Each probe stores markup in an attribute
 * and fails if that markup becomes an element on the page or reaches jQuery() as HTML.
 * The legitimate-markup checks make sure labels, names and fields still work.
 *
 * npm install --prefix /tmp/crm-attr-check jsdom jquery@3
 * NODE_PATH=/tmp/crm-attr-check/node_modules node tests/front-end-data-attribute-xss.cjs
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const ROOT = path.join(__dirname, '..');
const SCRIPTS = ["mp_global/assets/select_2/select2.min.js","mp_global/assets/mp_style/mpcrbm_global.js","assets/frontend/mpcrbm_registration.js"];
// Values WordPress normally prints on the page for these scripts.
const PAGE_SETUP = "var mpcrbm_ajax = { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'test' };\nvar mpcrbm_ajax_url = '/wp-admin/admin-ajax.php';\nvar mpcrbmBranchL10n = { ajax_url: '/wp-admin/admin-ajax.php', car_one_way_fees: [], currency: '$', strings: {} };\nvar mpcrbmL10n = { nameLabel: 'Name : ', qtyLabel: 'Quantity : ', priceLabel: 'Price : ' };\nvar mpcrbm_currency_decimal = '', mpcrbm_currency_position = '', mpcrbm_currency_symbol = '', mpcrbm_currency_thousands_separator = '';\nvar mpcrbm_date_format = 'D d M , yy', mpcrbm_date_format_without_year = 'D d M', mpcrbm_num_of_decimal = '';\nvar mpcrbm_empty_image_url = '', mpcrbm_site_url = 'https://example.test';";
// Inert marker element, stored the way WordPress keeps markup inside an attribute value.
const STORED = '&lt;img data-xss-probe src=&quot;data:,&quot;&gt;';

async function render(body) {
	const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>', {
		runScripts: 'outside-only',
		pretendToBeVisual: true,
		url: 'https://example.test/?p=1',
	});
	const win = dom.window;
	const $ = require('jquery')(win);
	const markupPassedToJquery = [];
	const init = $.fn.init;
	$.fn.init = function (selector, context, root) {
		if (typeof selector === 'string' && selector.indexOf('data-xss-probe') !== -1) {
			markupPassedToJquery.push(selector);
		}
		return new init(selector, context, root);
	};
	$.fn.init.prototype = init.prototype;
	$.ajax = function () { return $.Deferred(); };
	// jQuery UI widgets WordPress loads for these pages; not part of what is tested here.
	$.fn.datepicker = function () { return this; };
	win.jQuery = win.$ = $;
	win.alert = win.confirm = function () { return true; };
	win.scrollTo = function () {};
	win.eval(PAGE_SETUP);
	for (const file of SCRIPTS) {
		try {
			win.eval(fs.readFileSync(path.join(ROOT, file), 'utf8'));
		} catch (e) {
			throw new Error(file + ' failed to load: ' + e.message);
		}
	}
	await new Promise((resolve) => $(resolve));
	await wait(100);
	return { win, $, markupPassedToJquery };
}

function wait(ms) { return new Promise((resolve) => setTimeout(resolve, ms)); }

const probes = [
	{ name: "open-text", html: `<div class="mpcrbm"><div class="mpcrbm_tabs"><div class="tabLists"><div data-tabs-target="x" data-open-text="${STORED}"><span data-text>t</span></div></div><div class="tabsContent"><div data-tabs="x">c</div></div></div><b data-input-change="k">x</b></div>` },
	{ name: "close-text", html: `<div class="mpcrbm"><div class="mpcrbm_tabs"><div class="tabLists"><div data-tabs-target="x" data-open-text="A" data-close-text="${STORED}"><span data-text>A</span></div></div><div class="tabsContent"><div data-tabs="x">c</div></div></div><b data-input-change="k">x</b></div>` },
	{ name: "next-tabs open-text", html: `<div class="mpcrbm"><div class="mpcrbm_tab_next"><div class="tabListsNext"><div data-tabs-target-next="a" data-open-text="${STORED}"><span data-text>t</span></div><div data-tabs-target-next="b" data-open-text="${STORED}"><span data-text>t</span></div></div><div class="tabsContentNext"><div data-tabs-next="b">b</div><div data-tabs-next="a">a</div></div></div></div>` },
	{ name: "collapse-close-inside", html: `<div class="mpcrbm"><div class="mpcrbm_tabs"><div class="tabLists"><div data-tabs-target="x" data-collapse-target="y" data-collapse-close-inside="${STORED}">t</div></div><div class="tabsContent"><div data-tabs="x">c</div></div></div><b data-input-change="k">x</b></div>` },
	{ name: "input-text", html: `<div class="mpcrbm"><div class="mpcrbm_tabs"><div class="tabLists"><div data-tabs-target="x" ><textarea data-input-text="k" data-value="${STORED}"></textarea></div></div><div class="tabsContent"><div data-tabs="x">c</div></div></div><b data-input-change="k">x</b></div>` },
	{ name: "select2 dropdown-parent", html: `<div class="mpcrbm"><p class="mpcrbm_select2" data-dropdown-parent="${STORED}">s</p></div>` },
	{ name: "extra service id", html: `<div class="mpcrbm"><div class="mpcrbm_transport_search_area"><div class="mpcrbm_extra_service_summary"></div><div class="mpcrbm_extra_service_item"><div class="mpcrbm_tabs"><div class="tabLists"><div data-tabs-target="x" data-extra-item><textarea name="mpcrbm_extra_service[]" data-value="${STORED}"></textarea><textarea name="mpcrbm_extra_service_qty[]" data-price="1">1</textarea></div></div><div class="tabsContent"><div data-tabs="x">c</div></div></div></div></div></div>` },
	{ name: "transport-name", html: `<div class="mpcrbm_transport_search_area"><div class="mpcrbm_transport_summary"><span class="mpcrbm_product_name"></span></div><button class="mpcrbm_transport_select" data-transport-name="${STORED}" data-transport-price="1" data-post-id="1">x</button></div>`, click: ".mpcrbm_transport_select" },
];

const checks = [
	{
		name: "text toggle",
		html: `<div class="mpcrbm"><button id="k_t1" data-text-change data-open-text="Select Car" data-close-text="Selected"><span data-text>Select Car</span></button></div>`,
		act: "jQuery('#k_t1').trigger('click');window.__a=jQuery('#k_t1 [data-text]').html();jQuery('#k_t1').trigger('click');",
		read: "[window.__a, jQuery('#k_t1 [data-text]').html()]",
		expect: ["Selected","Select Car"],
	},
	{
		name: "text toggle with ampersand",
		html: `<div class="mpcrbm"><button id="k_t2" data-text-change data-open-text="Rock &amp; Roll" data-close-text="Done &amp; dusted"><span data-text>Rock &amp; Roll</span></button></div>`,
		act: "jQuery('#k_t2').trigger('click');",
		read: "jQuery('#k_t2 [data-text]').text()",
		expect: "Done & dusted",
	},
	{
		name: "default tab labels",
		html: `<div class="mpcrbm"><div class="mpcrbm_tabs"><div class="tabLists"><div data-tabs-target="#ka" data-open-text="1" data-close-text="Done"><span data-text>1</span></div><div data-tabs-target="#kb" data-open-text="2" data-close-text="Done"><span data-text>2</span></div></div><div class="tabsContent"><div data-tabs="#ka">A</div><div data-tabs="#kb">B</div></div></div></div>`,
		act: "",
		read: "jQuery('[data-tabs-target=\"#ka\"] [data-text], [data-tabs-target=\"#kb\"] [data-text]').map(function(){return this.innerHTML}).get()",
		expect: ["Done","2"],
	},
	{
		name: "select2 on a select",
		html: `<div class="mpcrbm"><select class="mpcrbm_select2" id="k_s2"><option>a</option><option>b</option></select></div>`,
		act: "",
		read: "jQuery('#k_s2').hasClass('select2-hidden-accessible')",
		expect: true,
	},
	{
		name: "input mirror",
		html: `<div class="mpcrbm"><input type="text" id="k_it" data-input-text="kk1"><span id="k_ic" data-input-change="kk1"></span></div>`,
		act: "jQuery('#k_it').val('Seat A & B').trigger('keyup');",
		read: "[jQuery('#k_ic').text(), jQuery('#k_ic').children().length]",
		expect: ["Seat A & B",0],
	},
	{
		name: "collapse close inside",
		html: `<div class="mpcrbm"><div id="k_zone"><div data-collapse="kc1" class="mActive" id="k_c1">x</div></div><button id="k_cb" data-collapse-target="kc2" data-mptrs-collapse="kc2" data-collapse-close-inside="#k_zone">b</button><div data-collapse="kc2" style="display:none">y</div></div>`,
		act: "jQuery('#k_cb').trigger('click');",
		read: "jQuery('#k_c1').hasClass('mActive')",
		expect: false,
	},
	{
		name: "vehicle name in summary",
		html: `<div class="mpcrbm_transport_search_area"><div class="mpcrbm_transport_summary"><span class="mpcrbm_product_name"></span><span class="mpcrbm_product_price"></span></div><button class="mpcrbm_transport_select" id="k_ts" data-transport-name="Toyota &amp; Co &#8211; 4x4" data-transport-price="10" data-base-price="10" data-post-id="1">x</button></div>`,
		act: "jQuery.ajax=function(){return jQuery.Deferred()};jQuery('#k_ts').trigger('click');",
		read: "jQuery('.mpcrbm_product_name').first().text()",
		expect: "Toyota & Co – 4x4",
	},
	{
		name: "extra service line",
		html: `<div class="mpcrbm_transport_search_area"><div class="mpcrbm_extra_service_summary"></div><div class="mpcrbm_extra_service_item"><div data-extra-item data-close-text="Selected"><span data-text>Select</span><input type="hidden" name="mpcrbm_extra_service[]" data-value="Child Seat &amp; Booster" value=""></div><input type="number" name="mpcrbm_extra_service_qty[]" data-price="5" value="2"></div></div>`,
		act: "jQuery('[name=\"mpcrbm_extra_service[]\"]').val('Child Seat & Booster').trigger('change');",
		read: "(function(){var r=jQuery('.mpcrbm_extra_service_summary [data-extra-service-id]');return [r.length,r.attr('data-extra-service-id'),r.attr('data-price'),r.find('._dFlex_alignCenter').text().replace(/\\s+/g,' ').trim(),r.find('.mpcrbm_product_price').text().trim()]})()",
		expect: [1,"Child Seat & Booster","5","Child Seat & Booster x2","10"],
	},
];

(async () => {
	let passed = 0;
	const failures = [];
	for (const probe of probes) {
		const { win, $, markupPassedToJquery } = await render(probe.html);
		try {
			for (let i = 0; i < (probe.click ? probe.clicks || 1 : 0); i++) {
				try { $(probe.click).first().trigger('click'); } catch (e) { /* a handler may need page data the probe lacks */ }
				await wait(150);
			}
			await wait(200);
			assert.equal(win.document.querySelectorAll('[data-xss-probe]').length, 0, 'stored attribute markup became an element');
			assert.deepEqual(markupPassedToJquery, [], 'stored attribute markup was passed to jQuery()');
			passed++;
		} catch (e) {
			failures.push(probe.name + ': ' + e.message.split('\n')[0]);
		}
		win.close();
	}
	for (const check of checks) {
		const { win } = await render(check.html);
		try {
			if (check.act) { win.eval(check.act); }
			await wait(900);
			const value = win.eval(check.read);
			assert.deepEqual(value === undefined ? undefined : JSON.parse(JSON.stringify(value)), check.expect);
			passed++;
		} catch (e) {
			failures.push(check.name + ': got ' + JSON.stringify(e.actual) + ' expected ' + JSON.stringify(e.expected) + (e.actual === undefined ? ' ' + e.message.split('\n')[0] : ''));
		}
		win.close();
	}
	if (failures.length) {
		console.error(failures.map((f) => 'FAIL ' + f).join('\n'));
		console.error(passed + ' passed, ' + failures.length + ' failed');
		process.exit(1);
	}
	console.log('front-end-data-attribute-xss.cjs: ' + passed + ' checks passed');
	process.exit(0);
})();
