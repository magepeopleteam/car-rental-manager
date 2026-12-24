/**
 * Car Rental Manager: closed and booked days are greyed out on the right day in every time zone.
 *
 * new Date('2026-12-25') is midnight UTC, so west of UTC it is still 24 December. The real
 * scripts are loaded into jsdom with flatpickr replaced by a recorder; the days they disable
 * must match the days the server sent. The file re-runs itself once per time zone.
 *
 * npm install --prefix /tmp/crm-calendar-check jsdom jquery@3
 * NODE_PATH=/tmp/crm-calendar-check/node_modules node tests/calendar-local-dates.cjs
 */
const { spawnSync } = require('node:child_process');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ZONES = ['America/Los_Angeles', 'America/New_York', 'UTC', 'Europe/Amsterdam', 'Asia/Dhaka', 'Pacific/Auckland'];
if (!process.env.CRM_ZONE) {
	const failed = ZONES.filter((zone) => spawnSync(process.execPath, [__filename], { stdio: 'inherit', env: { ...process.env, TZ: zone, CRM_ZONE: zone } }).status !== 0);
	console.log(failed.length ? 'FAILED in ' + failed.join(', ') : 'All ' + ZONES.length + ' time zones passed.');
	process.exit(failed.length ? 1 : 0);
}

const { JSDOM } = require('jsdom');
const pad = (n) => String(n).padStart(2, '0');
const ymd = (d) => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());

function load(body, script, setup = '') {
	const dom = new JSDOM('<!doctype html><body>' + body + '</body>', { runScripts: 'outside-only' });
	const w = dom.window;
	w.eval(fs.readFileSync(require.resolve('jquery/dist/jquery.js'), 'utf8'));
	w.eval('window.calls = []; window.flatpickr = function (target, options) { calls.push(options); return { set() {}, clear() {}, selectedDates: [] }; }; var mpcrbm_ajax = {};' + setup);
	w.eval(fs.readFileSync(path.join(__dirname, '..', script), 'utf8'));
	return w;
}
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const listed = (options) => Array.from(options.disable).filter((d) => typeof d !== 'function').map(ymd);

(async () => {
	const car = load(
		'<div class="mpcrbm_car_details"><input id="mpcrbm_off_dates" value="2026-12-25, 2027-01-01"><input id="mpcrbm_off_days" value=""><input id="mpcrbm_booked_dates" value="2027-03-28"></div>',
		'mp_global/assets/date-picker/date-picker.js', 'var mpcrbmWaitlist = {};'
	);
	await wait(20);
	assert.equal(car.calls.length, 2, 'pickup and return calendars');
	car.calls.forEach((options) => assert.deepEqual(listed(options), ['2026-12-25', '2027-01-01', '2027-03-28'], 'car page: closed and booked days'));
	const marked = (y, m, d) => {
		const day = car.document.createElement('span');
		day.dateObj = new Date(y, m, d);
		car.calls[0].onDayCreate([], '', {}, day);
		return day.classList.contains('mpcrbm-day-booked');
	};
	const next = new Date().getFullYear() + 1;
	if (next <= 2027) {
		assert.deepEqual([marked(2027, 2, 27), marked(2027, 2, 28), marked(2027, 2, 29)], [false, true, false], 'car page: the waitlist day');
	}

	const mine = load(
		'<div class="mpcrbm-mb-wrap"><div class="mpcrbm-mb-mod-section"><button class="js-mpcrbm-mod-open" data-target="mpcrbm-mod-date-form"></button><form id="mpcrbm-mod-date-form" data-unavailable-dates="2026-12-25,2027-01-01"><input class="mpcrbm-mod-datepicker"></form></div></div>',
		'assets/frontend/mpcrbm_my_bookings.js'
	);
	await wait(20);
	mine.jQuery('.js-mpcrbm-mod-open').trigger('click');
	await wait(200);
	assert.deepEqual(listed(mine.calls[0]), ['2026-12-25', '2027-01-01'], 'My Bookings: booked days');

	const now = new Date();
	const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
	const orders = load(
		'<button class="mpcrbm_filter_date" id="today"></button><table><tbody><tr id="a" data-filtar-pickup-date="' + ymd(now) + '"></tr><tr id="b" data-filtar-pickup-date="' + ymd(yesterday) + '"></tr></tbody></table>',
		'assets/admin/mpcrbm_order_lists.js'
	);
	await wait(20);
	orders.jQuery('#today').trigger('click');
	assert.deepEqual(['a', 'b'].map((id) => orders.document.getElementById(id).style.display !== 'none'), [true, false], 'order list: "today" filter');
	console.log('PASS ' + process.env.CRM_ZONE);
	process.exit(0);
})().catch((error) => {
	console.error('FAIL ' + process.env.CRM_ZONE + ': ' + error.message);
	process.exit(1);
});
