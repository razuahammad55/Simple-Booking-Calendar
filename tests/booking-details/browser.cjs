/* Booking detail modal checks against a disposable WordPress fixture. */
const fs = require('fs');
const http = require('http');
const { EventEmitter } = require('events');
const { chromium } = require('playwright-core');

const host = process.env.WP_TEST_HOST;
const target = process.env.WP_PROXY_TARGET;
const statePath = process.env.BBE_DETAILS_FIXTURE_STATE;
const loginToken = process.env.BBE_PAGINATION_LOGIN_TOKEN;
if (!host || !target || !statePath || !loginToken) {
    throw new Error('Set WP_TEST_HOST, WP_PROXY_TARGET, BBE_DETAILS_FIXTURE_STATE and BBE_PAGINATION_LOGIN_TOKEN for a disposable site.');
}
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
const origin = 'https://' + host;
const requests = [];
const events = new EventEmitter();
const heldDetails = new Map();
const failDetails = new Set();
let heldAction = null;
let checks = 0;
function check(value, message) {
    checks++;
    if (!value) throw new Error(message);
}
function deferred() {
    let resolve;
    const promise = new Promise(done => { resolve = done; });
    return { promise, resolve };
}
function count(action, id) {
    return requests.filter(entry => entry.action === action && (!id || entry.id === String(id))).length;
}
function waitForRequest(action, id, after = 0) {
    if (count(action, id) > after) return Promise.resolve();
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => { events.off('request', onRequest); reject(new Error('Timed out waiting for ' + action + ' for ' + id + ' after ' + after + '; observed ' + JSON.stringify(requests))); }, 30000);
        function onRequest() {
            if (count(action, id) > after) {
                clearTimeout(timer);
                events.off('request', onRequest);
                resolve();
            }
        }
        events.on('request', onRequest);
    });
}
function localRequest(method, path, headers = {}, body) {
    return new Promise((resolve, reject) => {
        const url = new URL(path, target);
        const request = http.request(url, { method, headers: { ...headers, host, 'x-forwarded-proto': 'https' } }, response => {
            const chunks = [];
            response.on('data', chunk => chunks.push(chunk));
            response.on('end', () => resolve({ status: response.statusCode, headers: response.headers, body: Buffer.concat(chunks) }));
        });
        request.on('error', reject);
        if (body) request.write(body);
        request.end();
    });
}
function cookieObject(raw) {
    const parts = raw.split(';').map(part => part.trim());
    const index = parts[0].indexOf('=');
    const cookie = { name: parts[0].slice(0, index), value: parts[0].slice(index + 1), domain: host, path: '/' };
    for (const part of parts.slice(1)) {
        const split = part.indexOf('=');
        const key = (split < 0 ? part : part.slice(0, split)).toLowerCase();
        const value = split < 0 ? '' : part.slice(split + 1);
        if (key === 'path') cookie.path = value;
        if (key === 'secure') cookie.secure = true;
        if (key === 'httponly') cookie.httpOnly = true;
    }
    return cookie;
}
function view(page, id) {
    return page.locator(`.bbe-booking-row[data-id="${id}"] .bbe-btn-view`);
}

(async () => {
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.CHROMIUM_PATH || undefined,
        args: process.env.BBE_CHROMIUM_ARGS ? JSON.parse(process.env.BBE_CHROMIUM_ARGS) : ['--no-sandbox', '--disable-dev-shm-usage'],
    });
    const context = await browser.newContext({ viewport: { width: 1365, height: 1050 } });
    const failures = [];
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.host !== host) return route.abort();
        try {
            const isAjax = url.pathname.endsWith('/admin-ajax.php') && request.method() === 'POST';
            const params = isAjax ? new URLSearchParams(request.postData() || '') : null;
            const action = params && params.get('action');
            const id = params && params.get('booking_id');
            const detailGate = action === 'bbe_get_booking_details' ? heldDetails.get(id) : null;
            if (action) {
                requests.push({ action, id });
                events.emit('request');
            }
            if (action === 'bbe_update_booking_status' && heldAction) {
                const gate = heldAction;
                await gate.promise;
                await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: false, data: { message: 'Simulated action failure.' } }) });
                return;
            }
            if (action === 'bbe_get_booking_details' && failDetails.delete(id)) {
                await route.fulfill({ status: 500, contentType: 'application/json', body: '{}' });
                return;
            }
            const headers = await request.allHeaders();
            delete headers.host;
            delete headers['content-length'];
            const result = await localRequest(request.method(), url.pathname + url.search, headers, request.postDataBuffer());
            if (detailGate) await detailGate.promise;
            const cookies = result.headers['set-cookie'] || [];
            if (cookies.length) await context.addCookies(cookies.map(cookieObject));
            const responseHeaders = {};
            for (const [key, value] of Object.entries(result.headers)) {
                if (key !== 'set-cookie' && key !== 'transfer-encoding' && value !== undefined) {
                    responseHeaders[key] = Array.isArray(value) ? value.join(', ') : value;
                }
            }
            await route.fulfill({ status: result.status, headers: responseHeaders, body: result.body });
        } catch (error) {
            // Closing a modal intentionally aborts its outstanding Ajax request.
            if (!/aborted|cancelled|closed|disposed|invalid interception/i.test(error.message)) failures.push(error.message);
            try { await route.abort(); } catch (_) { /* Already cancelled. */ }
        }
    });
    const page = await context.newPage();
    page.on('pageerror', error => failures.push(error.message));
    const login = await localRequest('GET', '/bbe-pagination-login.php', { 'x-bbe-test-token': loginToken });
    check(login.status === 200 && (login.headers['set-cookie'] || []).length > 0, 'disposable administrator login succeeds');
    await context.addCookies((login.headers['set-cookie'] || []).map(cookieObject));
    const url = origin + '/wp-admin/admin.php?' + new URLSearchParams({ page: 'bbe-bookings', s: state.marker });
    await page.goto(url, { waitUntil: 'load' });
    check(await page.locator('.bbe-booking-row').count() === 2, 'fixture bookings are shown');
    check(await page.locator('.bbe-actions-cell').evaluateAll(cells => cells.every(cell => cell.querySelectorAll('button').length === 1 && cell.querySelector('button').textContent.trim() === 'Booking Details')), 'Actions cells contain only Booking Details');
    const modal = page.locator('#bbe-modal');
    const guestId = String(state.guest_id);
    const manualId = String(state.manual_id);

    // A deliberately stalled request must not delay opening the dialog.
    let gate = deferred();
    heldDetails.set(guestId, gate);
    let before = count('bbe_get_booking_details', guestId);
    await view(page, guestId).click();
    await waitForRequest('bbe_get_booking_details', guestId, before);
    check(await modal.isVisible() && await modal.locator('.bbe-booking-state').isVisible(), 'slow request opens an immediate loading dialog');
    check(await modal.locator('#bbe-modal-body').getAttribute('aria-busy') === 'true' && await modal.locator('[aria-live="polite"]').count() === 1, 'loading is announced accessibly');
    check(await page.evaluate(() => document.activeElement.classList.contains('bbe-modal-x')), 'opening moves focus into the dialog');
    check(await modal.locator('[role="dialog"]').getAttribute('aria-labelledby') === 'bbe-booking-modal-title', 'loading and loaded dialog has a programmatic name');
    await page.keyboard.press('Escape');
    check(!(await modal.isVisible()) && await view(page, guestId).evaluate(el => document.activeElement === el), 'Escape closes loading dialog and restores focus');
    heldDetails.delete(guestId);
    gate.resolve();
    await page.waitForTimeout(250);
    check(!(await modal.isVisible()) && await modal.locator('.bbe-details').count() === 0, 'late response cannot reopen a closed dialog');

    // Two views in quick succession must never display the first response last.
    gate = deferred();
    heldDetails.set(guestId, gate);
    before = count('bbe_get_booking_details', guestId);
    await view(page, guestId).click();
    await waitForRequest('bbe_get_booking_details', guestId, before);
    await page.evaluate(id => document.querySelector(`.bbe-booking-row[data-id="${id}"] .bbe-btn-view`).click(), manualId);
    await modal.locator(`.bbe-details[data-booking-id="${manualId}"]`).waitFor({ timeout: 30000 });
    heldDetails.delete(guestId);
    gate.resolve();
    await page.waitForTimeout(250);
    check(await modal.locator(`.bbe-details[data-booking-id="${manualId}"]`).count() === 1, 'rapid details clicks cannot replace the latest booking with stale details');
    check(!(await modal.locator('.bbe-submission').evaluate(el => el.open)), 'manual booking device details start collapsed');
    await modal.locator('.bbe-submission summary').click();
    check((await modal.locator('.bbe-submission-values').innerText()).includes('Unavailable'), 'manual booking has a graceful metadata fallback');
    await modal.locator('.bbe-modal-x').click();
    check(await view(page, manualId).evaluate(el => document.activeElement === el), 'closing the latest view restores its trigger');

    // A failed request provides a retry in the dialog rather than a dead button.
    await page.reload({ waitUntil: 'load' });
    failDetails.add(guestId);
    await view(page, guestId).click();
    await modal.locator('[role="alert"]').waitFor({ timeout: 30000 });
    check((await modal.locator('[role="alert"]').innerText()).includes('Could not load booking details'), 'failed request displays an accessible error');
    check(await modal.locator('.bbe-booking-retry').isVisible() && await modal.locator('#bbe-modal-body').getAttribute('aria-busy') === 'false', 'failure offers a retry and clears busy state');
    await modal.locator('.bbe-booking-retry').click();
    await modal.locator(`.bbe-details[data-booking-id="${guestId}"]`).waitFor({ timeout: 30000 });
    check(await modal.locator('.bbe-details-table').isVisible(), 'retry loads the real booking');
    await modal.locator('.bbe-modal-x').click();

    // Hover/focus prefetch saves a round trip when the administrator clicks.
    await page.reload({ waitUntil: 'load' });
    const prefetched = page.waitForResponse(response => {
        const req = response.request();
        if (!req.url().includes('/admin-ajax.php') || req.method() !== 'POST') return false;
        const params = new URLSearchParams(req.postData() || '');
        return params.get('action') === 'bbe_get_booking_details' && params.get('booking_id') === guestId;
    }, { timeout: 30000 });
    await view(page, guestId).hover();
    await prefetched;
    await page.waitForTimeout(100);
    before = count('bbe_get_booking_details', guestId);
    await view(page, guestId).click();
    await modal.locator(`.bbe-details[data-booking-id="${guestId}"]`).waitFor({ timeout: 30000 });
    await page.waitForTimeout(200);
    check(count('bbe_get_booking_details', guestId) === before, 'a completed prefetch opens without a second detail request');
    check((await modal.locator('.bbe-details-title-line').innerText()).includes('Pending') && (await modal.locator('.bbe-ref').innerText()).trim() === state.reference, 'header shows guest, status and reference');
    const stay = await modal.locator('.bbe-details-stay').innerText();
    check(stay.includes('$155 × 1 night') && stay.includes('$155.00') && stay.includes('3 guests'), 'stay card shows nights, guests, rate and total');
    check((await modal.locator('.bbe-details-notes').innerText()).includes('Arriving around 4:00 PM.'), 'guest note appears in its callout');
    check(await modal.locator('.bbe-email-guest[href^="mailto:"]').count() === 1 && await modal.locator('.bbe-btn-approve').count() === 1 && await modal.locator('.bbe-btn-reject').count() === 1, 'email, approve and decline are available in the dialog');
    check(await modal.locator('.bbe-details-more .bbe-btn-delete .bbe-delete-icon').count() === 1, 'permanent delete remains accessible with a cross icon');

    const submission = modal.locator('.bbe-submission');
    check(!(await submission.evaluate(el => el.open)) && await modal.locator('.bbe-submission-values').isHidden(), 'Device & IP is collapsed by default');
    await submission.locator('summary').focus();
    await page.keyboard.press('Space');
    check(await submission.evaluate(el => el.open), 'Device & IP can be expanded with the keyboard');
    check((await modal.locator('.bbe-submission-values').innerText()).includes(state.ip) && (await modal.locator('.bbe-submission-values').innerText()).includes('Desktop · Chrome 131 · Windows'), 'submitted IP and coarse device are displayed');
    await page.keyboard.press('Space');
    check(!(await submission.evaluate(el => el.open)), 'Device & IP can be collapsed with the keyboard');
    await page.keyboard.press('Space');
    check(await submission.evaluate(el => el.open), 'Device & IP can be reopened with the keyboard');
    await modal.locator('.bbe-modal-x').focus();
    await page.keyboard.press('Shift+Tab');
    check(await modal.locator('[role="dialog"]').evaluate(el => el.contains(document.activeElement)), 'reverse Tab stays inside the modal');
    await page.keyboard.press('Tab');
    check(await page.evaluate(() => document.activeElement.classList.contains('bbe-modal-x')), 'Tab wraps back to the close control');
    await modal.locator('.bbe-details-more summary').click();
    check(await modal.locator('.bbe-btn-delete').isVisible(), 'more-actions menu exposes delete');
    await modal.locator('.bbe-details-more summary').click();

    for (const width of [1365, 700, 375, 320]) {
        await page.setViewportSize({ width, height: 900 });
        const layout = await modal.locator('.bbe-modal-panel').evaluate(panel => {
            const box = panel.getBoundingClientRect();
            return { left: box.left, right: box.right, width: box.width, scroll: panel.scrollWidth, client: panel.clientWidth, viewport: window.innerWidth };
        });
        check(layout.width <= 700.1 && layout.left >= -0.5 && layout.right <= layout.viewport + 0.5, width + 'px viewport keeps the modal at or under 700px and inside the screen');
        check(layout.scroll <= layout.client + 1, width + 'px viewport has no horizontal modal overflow');
        await modal.locator('.bbe-btn-approve').scrollIntoViewIfNeeded();
        const button = await modal.locator('.bbe-btn-approve').boundingBox();
        check(button && button.width >= 80 && button.height >= 36 && button.x >= 0 && button.x + button.width <= width + 1, width + 'px viewport keeps the primary action usable');
    }
    await page.setViewportSize({ width: 1365, height: 1050 });
    await modal.locator('.bbe-modal-panel').evaluate(el => { el.scrollTop = 0; });
    const desktopWidth = await modal.locator('.bbe-modal-panel').evaluate(el => el.getBoundingClientRect().width);
    check(Math.abs(desktopWidth - 700) < 1, 'desktop modal width is exactly 700px');
    if (process.env.BBE_DETAILS_SCREENSHOT) await modal.locator('.bbe-modal-panel').screenshot({ path: process.env.BBE_DETAILS_SCREENSHOT });

    // Invalidate cached View data while an action is in flight, including after
    // the user closes and reopens the dialog. The response here is simulated.
    gate = deferred();
    heldAction = gate;
    page.once('dialog', dialog => dialog.accept());
    before = count('bbe_update_booking_status', guestId);
    await modal.locator('.bbe-btn-reject').click();
    await waitForRequest('bbe_update_booking_status', guestId, before);
    check(await modal.locator('.bbe-btn-approve').isDisabled() && await modal.locator('.bbe-btn-reject').isDisabled(), 'one in-flight action disables competing status controls');
    await modal.locator('.bbe-modal-x').click();
    await view(page, guestId).click();
    check((await modal.locator('.bbe-booking-state').innerText()).includes('Updating booking'), 'reopening during an action never restores stale controls');
    heldAction = null;
    gate.resolve();
    await modal.locator('[role="alert"]').waitFor({ timeout: 30000 });
    check((await modal.locator('[role="alert"]').innerText()).includes('Simulated action failure'), 'action failure is reported in the modal');
    before = count('bbe_get_booking_details', guestId);
    await modal.locator('.bbe-booking-retry').click();
    await modal.locator(`.bbe-details[data-booking-id="${guestId}"]`).waitFor({ timeout: 30000 });
    check(count('bbe_get_booking_details', guestId) > before, 'retry after a failed action fetches fresh details rather than reusing stale cache');
    check(failures.length === 0, 'browser has no uncaught page or proxy errors: ' + failures.join('; '));
    await browser.close();
    console.log(`Booking details browser: ${checks} assertions passed.`);
})().catch(error => {
    console.error('FAIL:', error.stack || error.message);
    process.exit(1);
});
