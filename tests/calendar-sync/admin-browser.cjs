/* Admin calendar/booking checks against a disposable WordPress fixture. */
const fs = require('fs');
const http = require('http');
const { chromium } = require('playwright-core');

const host = process.env.WP_TEST_HOST;
const target = process.env.WP_PROXY_TARGET;
const statePath = process.env.BBE_ADMIN_FIXTURE_STATE;
const loginToken = process.env.BBE_PAGINATION_LOGIN_TOKEN;
if (!host || !target || !statePath) {
    throw new Error('Set WP_TEST_HOST, WP_PROXY_TARGET and BBE_ADMIN_FIXTURE_STATE for a disposable site.');
}
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
const origin = 'https://' + host;
let checks = 0;
function check(value, message) {
    checks++;
    if (!value) throw new Error(message);
}
function localRequest(method, path, headers = {}, body) {
    return new Promise((resolve, reject) => {
        const url = new URL(path, target);
        const req = http.request(url, { method, headers: { ...headers, host, 'x-forwarded-proto': 'https' } }, response => {
            const chunks = [];
            response.on('data', chunk => chunks.push(chunk));
            response.on('end', () => resolve({ status: response.statusCode, headers: response.headers, body: Buffer.concat(chunks) }));
        });
        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}
function cookieObject(raw) {
    const parts = raw.split(';').map(part => part.trim());
    const index = parts[0].indexOf('=');
    const cookie = { name: parts[0].slice(0, index), value: parts[0].slice(index + 1), domain: host, path: '/', secure: true };
    for (const part of parts.slice(1)) {
        const split = part.indexOf('=');
        const key = (split < 0 ? part : part.slice(0, split)).toLowerCase();
        const value = split < 0 ? '' : part.slice(split + 1);
        if (key === 'path') cookie.path = value;
        if (key === 'httponly') cookie.httpOnly = true;
    }
    return cookie;
}

(async () => {
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.CHROMIUM_PATH || undefined,
        args: ['--no-sandbox', '--disable-dev-shm-usage'],
    });
    const context = await browser.newContext({ viewport: { width: 1365, height: 900 } });
    const failures = [];
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.host !== host) return route.abort();
        try {
            const headers = await request.allHeaders();
            delete headers.host;
            delete headers['content-length'];
            const result = await localRequest(request.method(), url.pathname + url.search, headers, request.postDataBuffer());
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
            failures.push(error.message);
            await route.abort();
        }
    });
    const page = await context.newPage();
    page.on('pageerror', error => failures.push(error.message));
    // Prefer the token-protected helper on a local disposable site; the
    // original Playground auto-login fixture remains supported as a fallback.
    const fixtureHeaders = loginToken ? { 'x-bbe-test-token': loginToken } : {};
    const login = await localRequest('GET', loginToken ? '/bbe-pagination-login.php' : '/', fixtureHeaders);
    await context.addCookies((login.headers['set-cookie'] || []).map(cookieObject));
    const year = Number(state.manual_start.slice(0, 4));
    const month = Number(state.manual_start.slice(5, 7));
    const calendarUrl = origin + '/wp-admin/admin.php?' + new URLSearchParams({ page: 'bbe-calendar', property: state.property_a, year, month });
    await page.goto(calendarUrl, { waitUntil: 'load' });
    const menu = page.locator('#toplevel_page_bbe-bookings .wp-submenu');
    const menuText = await menu.innerText();
    check(menuText.includes('iCal Sync') && !menuText.includes('Blocked Dates') && !menuText.includes('Calendar Synchronization'), 'admin submenu has iCal Sync and no Blocked Dates item');
    check(await page.locator('#bbe-manual-blocks-trigger').isVisible(), 'calendar has Blocked dates button');
    check((await page.locator(`.bbe-cell[data-date="${state.import_start}"] .bbe-cell-sources`).innerText()).includes('Airbnb'), 'import source is visible in the current calendar');
    check(await page.locator(`.bbe-cell[data-date="${state.manual_start}"]`).evaluate(element => element.classList.contains('is-blocked')), 'manual range is blocked before removal');

    await page.locator('#bbe-manual-blocks-trigger').click();
    const modal = page.locator('#bbe-modal');
    const dialog = modal.locator('[role="dialog"]');
    check(await dialog.isVisible() && await dialog.getAttribute('aria-modal') === 'true', 'manual list opens as a labelled modal');
    check(await page.evaluate(() => document.activeElement.classList.contains('bbe-modal-x')), 'modal moves focus to its close button');
    await page.keyboard.press('Shift+Tab');
    check(await page.evaluate(() => document.querySelector('#bbe-modal [role="dialog"]').contains(document.activeElement)), 'reverse Tab remains inside the modal');
    await page.keyboard.press('Tab');
    check(await page.evaluate(() => document.activeElement.classList.contains('bbe-modal-x')), 'Tab wraps focus back to the close button');
    check(await page.locator('#bbe-manual-blocks-filter').inputValue() === String(state.property_a), 'modal defaults to the current suite');
    const alpha = page.locator(`#bbe-manual-blocks-table tr[data-id="${state.manual_a}"]`);
    const beta = page.locator(`#bbe-manual-blocks-table tr[data-id="${state.manual_b}"]`);
    check(await alpha.isVisible() && !(await beta.isVisible()), 'other suite manual rows are filtered initially');
    check(await page.locator(`#bbe-manual-blocks-table tr[data-id="${state.import_current}"]`).count() === 0, 'imported blocks never enter manual list');
    await page.locator('#bbe-manual-blocks-filter').selectOption('0');
    check(await alpha.isVisible() && await beta.isVisible(), 'all-suites filter exposes manual blocks across suites');
    await page.locator('#bbe-manual-blocks-filter').selectOption(String(state.property_b));
    check(!(await alpha.isVisible()) && await beta.isVisible(), 'specific suite filter isolates its blocks');
    await page.locator('#bbe-manual-blocks-filter').selectOption(String(state.property_c));
    check(await page.locator('#bbe-manual-blocks-empty').isVisible(), 'empty state follows the selected suite');
    await page.locator('#bbe-manual-blocks-filter').selectOption(String(state.property_a));

    const refused = await page.evaluate(async id => {
        const body = new URLSearchParams({ action: 'bbe_delete_blocked_date', nonce: bbeAdmin.nonce, block_id: id });
        return (await fetch(bbeAdmin.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' })).json();
    }, String(state.import_current));
    check(refused.success === false && refused.data.message.includes('imported'), 'admin cannot remove an imported row through the manual endpoint');
    const invalidNonce = await page.evaluate(async id => {
        const body = new URLSearchParams({ action: 'bbe_delete_blocked_date', nonce: 'invalid', block_id: id });
        const response = await fetch(bbeAdmin.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' });
        return { status: response.status, body: (await response.text()).trim() };
    }, String(state.manual_a));
    check(invalidNonce.status === 403 && invalidNonce.body === '-1', 'invalid removal nonce is rejected');
    const subscriber = await localRequest('GET', '/bbe-ajax-run.php?fixture=run', { ...fixtureHeaders, cookie: 'playground_auto_login_already_happened=1' });
    const subscriberCookie = (subscriber.headers['set-cookie'] || []).map(value => value.split(';')[0]).concat('playground_auto_login_already_happened=1').join('; ');
    const nonceResponse = await localRequest('GET', '/bbe-ajax-run.php?fixture=run&nonce=1', { ...fixtureHeaders, cookie: subscriberCookie });
    const subscriberNonce = JSON.parse(nonceResponse.body.toString()).nonce;
    const body = new URLSearchParams({ action: 'bbe_delete_blocked_date', nonce: subscriberNonce, block_id: String(state.manual_a) }).toString();
    const subscriberResult = await localRequest('POST', '/wp-admin/admin-ajax.php', { cookie: subscriberCookie, 'content-type': 'application/x-www-form-urlencoded' }, body);
    check(JSON.parse(subscriberResult.body.toString()).success === false && subscriberResult.body.toString().includes('Permission denied'), 'subscriber with valid nonce cannot remove blocks');

    page.once('dialog', dialogBox => dialogBox.accept());
    const refresh = page.waitForResponse(response => response.url().includes('admin-ajax.php') && (response.request().postData() || '').includes('action=bbe_admin_get_calendar'), { timeout: 30000 });
    await alpha.locator('.bbe-btn-unblock').click();
    await refresh;
    await page.waitForFunction(date => {
        const cell = document.querySelector('.bbe-cell[data-date="' + date + '"]');
        return cell && cell.classList.contains('is-available');
    }, state.manual_start, { timeout: 30000 });
    check(await alpha.count() === 0, 'successful removal updates the modal without closing it');
    check(await dialog.isVisible(), 'modal stays open after manual removal');
    check(await page.locator(`.bbe-cell[data-date="${state.manual_start}"]`).evaluate(element => element.classList.contains('is-available')), 'calendar refreshes after manual removal');
    check((await page.locator(`.bbe-cell[data-date="${state.import_start}"] .bbe-cell-sources`).innerText()).includes('Airbnb'), 'calendar refresh keeps imported source labels');
    await page.keyboard.press('Escape');
    check(!(await modal.isVisible()) && await page.evaluate(() => document.activeElement.id) === 'bbe-manual-blocks-trigger', 'Escape closes the modal and restores focus');
    await page.locator('#bbe-manual-blocks-trigger').click();
    check(await alpha.count() === 0, 'removed row stays absent after reopening');
    await page.setViewportSize({ width: 390, height: 844 });
    const mobile = await dialog.evaluate(element => {
        const panel = element.getBoundingClientRect();
        const table = element.querySelector('.bbe-manual-table-wrap');
        return { left: panel.left, right: panel.right, viewport: window.innerWidth, scrollWidth: table.scrollWidth, clientWidth: table.clientWidth, overflow: getComputedStyle(table).overflowX };
    });
    check(mobile.left >= 0 && mobile.right <= mobile.viewport + 1 && mobile.scrollWidth > mobile.clientWidth && mobile.overflow === 'auto', 'mobile modal fits viewport and table can scroll horizontally');
    await page.locator('.bbe-modal-x').click();
    await page.setViewportSize({ width: 1365, height: 900 });

    await page.goto(origin + '/wp-admin/admin.php?' + new URLSearchParams({ page: 'bbe-calendar', property: state.property_a, year: 2020, month: 1 }), { waitUntil: 'load' });
    check((await page.locator('.bbe-cell[data-date="2020-01-10"] .bbe-cell-sources').innerText()).includes('Airbnb'), 'past imported source is visible');
    await page.goto(origin + '/wp-admin/admin.php?' + new URLSearchParams({ page: 'bbe-calendar', property: state.property_a, year: 2099, month: 4 }), { waitUntil: 'load' });
    check((await page.locator('.bbe-cell[data-date="2099-04-11"] .bbe-cell-sources').innerText()).includes('Airbnb · Vrbo'), 'both sources are visible beyond booking horizon');
    await page.goto(origin + '/wp-admin/admin.php?' + new URLSearchParams({ page: 'bbe-calendar', property: state.property_b, year: 2099, month: 4 }), { waitUntil: 'load' });
    check((await page.locator('.bbe-cell[data-date="2099-04-11"] .bbe-cell-sources').innerText()).includes('Imported calendar'), 'other suite shows its own unknown source');
    await page.goto(origin + '/wp-admin/admin.php?' + new URLSearchParams({ page: 'bbe-blocked', property: state.property_b }), { waitUntil: 'load' });
    check(await page.locator(`#bbe-manual-blocks-table tr[data-id="${state.manual_b}"]`).isVisible(), 'old direct Blocked Dates URL remains usable');
    check(await page.locator(`#bbe-manual-blocks-table tr[data-id="${state.import_current}"]`).count() === 0, 'old direct URL is manual-only');

    await page.goto(origin + '/wp-admin/edit.php?' + new URLSearchParams({ post_type: 'bbe_suite', s: 'Admin Fixture' }), { waitUntil: 'load' });
    check((await page.locator('th.column-bbe_rate').first().innerText()).includes('Rate Per Night') && (await page.locator('th.column-bbe_calendar_sync').first().innerText()).includes('Calendar Sync'), 'suite list shows both column headings');
    const rowA = page.locator(`#post-${state.post_a}`);
    const rowB = page.locator(`#post-${state.post_b}`);
    const rowC = page.locator(`#post-${state.post_c}`);
    check((await rowA.locator('.column-bbe_rate').innerText()).includes('$1,234.50'), 'suite list shows formatted nightly rate');
    check((await rowA.locator('.column-bbe_calendar_sync').innerText()).includes('2 calendars'), 'suite list counts both saved URLs including paused feed');
    check((await rowB.locator('.column-bbe_calendar_sync').innerText()).includes('No calendar') && (await rowB.locator('.column-bbe_rate').innerText()).trim() === '—', 'suite without calendar and rate shows empty states');
    check((await rowC.locator('.column-bbe_calendar_sync').innerText()).includes('1 calendar'), 'suite list uses singular count');
    const green = await rowA.locator('.bbe-sync-dot').evaluate(element => getComputedStyle(element).backgroundColor);
    const gray = await rowB.locator('.bbe-sync-dot').evaluate(element => getComputedStyle(element).backgroundColor);
    check(green === 'rgb(34, 130, 78)' && gray === 'rgb(146, 156, 165)', 'configured and empty indicators have green and gray dots');

    await page.goto(origin + '/wp-admin/admin.php?' + new URLSearchParams({ page: 'bbe-bookings', s: state.booking_ref }), { waitUntil: 'load' });
    const bookingRow = page.locator(`.bbe-booking-row[data-id="${state.booking_id}"]`);
    check((await bookingRow.locator('td').nth(6).innerText()).trim() === 'Mar 9, 2024', 'booking list received date uses WordPress timezone');
    await bookingRow.locator('.bbe-btn-view').click();
    await page.locator('#bbe-modal .bbe-details-table').waitFor({ timeout: 30000 });
    const received = page.locator('#bbe-modal .bbe-details-table tr').filter({ has: page.locator('th', { hasText: 'Received' }) });
    check((await received.locator('td').innerText()).trim() === 'March 9, 2024 · 8:30 pm', 'booking detail received time agrees with local list date');
    check(failures.length === 0, 'browser has no uncaught page or proxy errors: ' + failures.join('; '));
    await browser.close();
    console.log(`Admin browser: ${checks} assertions passed.`);
})().catch(error => {
    console.error('FAIL:', error.stack || error.message);
    process.exit(1);
});
