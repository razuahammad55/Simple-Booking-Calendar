/* Browser checks for the disposable WordPress fixture. Requires Playwright. */
const fs = require('fs');
const http = require('http');
const { chromium } = require('playwright');

const host = process.env.WP_TEST_HOST;
const target = process.env.WP_PROXY_TARGET;
const statePath = process.env.BBE_FIXTURE_STATE;
if (!host || !target || !statePath) {
    throw new Error('Set WP_TEST_HOST, WP_PROXY_TARGET and BBE_FIXTURE_STATE for a disposable test site.');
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
            delete headers['host'];
            delete headers['content-length'];
            const result = await localRequest(request.method(), url.pathname + url.search, headers, request.postDataBuffer());
            const cookieHeaders = result.headers['set-cookie'] || [];
            if (cookieHeaders.length) await context.addCookies(cookieHeaders.map(cookieObject));
            const responseHeaders = {};
            for (const [key, value] of Object.entries(result.headers)) {
                if (key !== 'set-cookie' && key !== 'transfer-encoding' && value !== undefined) {
                    responseHeaders[key] = Array.isArray(value) ? value.join(', ') : value;
                }
            }
            await route.fulfill({ status: result.status, headers: responseHeaders, body: result.body });
        } catch (error) {
            failures.push(error.message);
            console.error('Fixture proxy error:', error.message);
            await route.abort();
        }
    });
    const page = await context.newPage();
    page.on('pageerror', error => failures.push(error.message));
    const login = await localRequest('GET', '/');
    await context.addCookies((login.headers['set-cookie'] || []).map(cookieObject));
    await page.goto(origin + '/wp-admin/admin.php?page=bbe-calendar-sync', { waitUntil: 'domcontentloaded' });
    check((await page.locator('h1').innerText()).includes('Calendar Synchronization'), 'synchronization page renders');
    check(await page.locator('#bbe-sync-all').count() === 1, 'one all-suites sync button is present');
    const intervalValues = await page.locator('select[name="ical_sync_interval"] option').evaluateAll(options => options.map(option => option.value));
    check(intervalValues.join(',') === '5,10,15,30', 'four requested refresh intervals are visible');
    check((await page.locator('.bbe-cron-command').innerText()).includes('/wp-cron.php'), 'hosting cron instructions are visible');
    await page.locator('select[name="ical_sync_interval"]').selectOption('10');
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30000 }),
        page.locator('button[name="bbe_save_calendar_settings"]').click(),
    ]);
    check(await page.locator('select[name="ical_sync_interval"]').inputValue() === '10', 'selected interval persists through the real form');
    check((await page.locator('.bbe-notice-ok').innerText()).includes('saved'), 'settings save reports success');
    const total = await page.locator('.bbe-sync-job').count();
    check(total > 0, 'connected feeds are listed across suites');
    const targetProperty = await page.locator('.bbe-sync-job').first().getAttribute('data-property');
    const targetFeed = await page.locator('.bbe-sync-job').first().getAttribute('data-feed');
    const invalidNonce = await page.evaluate(async ({ property, feed }) => {
        const body = new URLSearchParams({ action: 'bbe_ical_sync_feed', nonce: 'invalid', property, feed });
        const response = await fetch(bbeAdmin.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' });
        return { status: response.status, body: await response.text() };
    }, { property: targetProperty, feed: targetFeed });
    check(invalidNonce.status === 403 && invalidNonce.body.trim() === '-1', 'invalid AJAX nonce is rejected');
    const subscriber = await localRequest('GET', '/bbe-ajax-run.php?fixture=run', { cookie: 'playground_auto_login_already_happened=1' });
    check(subscriber.status === 200, 'subscriber permission fixture is available');
    const subscriberCookie = (subscriber.headers['set-cookie'] || []).map(value => value.split(';')[0]).concat('playground_auto_login_already_happened=1').join('; ');
    const nonceResponse = await localRequest('GET', '/bbe-ajax-run.php?fixture=run&nonce=1', { cookie: subscriberCookie });
    check(nonceResponse.status === 200, 'subscriber session is authenticated');
    const subscriberNonce = JSON.parse(nonceResponse.body.toString()).nonce;
    for (const action of ['bbe_ical_sync_feed', 'bbe_ical_rotate_token']) {
        const body = new URLSearchParams({ action, nonce: subscriberNonce, property: targetProperty, feed: targetFeed }).toString();
        const response = await localRequest('POST', '/wp-admin/admin-ajax.php', { cookie: subscriberCookie, 'content-type': 'application/x-www-form-urlencoded' }, body);
        const result = JSON.parse(response.body.toString());
        check(result.success === false && result.data.message.includes('Permission denied'), 'subscriber with valid nonce cannot invoke ' + action + ': ' + response.body.toString());
    }
    await page.locator('#bbe-sync-all').click();
    await page.locator('#bbe-sync-all-result').getByText(/Finished:/).waitFor({ timeout: 90000 });
    const summary = await page.locator('#bbe-sync-all-result').innerText();
    check(summary.includes(`${total} synchronized, 0 failed`), 'sync-all completes every active source');
    check(await page.locator('.bbe-sync-job .bbe-sync-line-result').filter({ hasText: 'Synchronized:' }).count() === total, 'sync-all reports each result');

    await page.goto(origin + '/wp-admin/post.php?post=' + state.legacy_post + '&action=edit', { waitUntil: 'domcontentloaded' });
    const box = page.locator('#bbe_calendar_connections');
    check(await box.count() === 1 && (await box.innerText()).includes('Import calendars'), 'suite has Calendar Connections box');
    const firstUrl = await box.locator('#bbe-export-url').inputValue();
    check(firstUrl.includes('/calendar/') && firstUrl.endsWith('.ics'), 'suite shows the private .ics path');
    check(await box.locator('.bbe-feed-row').count() === 1, 'migrated connection is visible');
    await box.locator('.bbe-feed-row').first().locator('.bbe-sync-feed').click();
    await box.locator('.bbe-feed-row').first().locator('.bbe-feed-status').getByText(/Synchronized:/).waitFor({ timeout: 30000 });
    check(true, 'individual saved feed synchronizes from the suite editor');
    await box.locator('#bbe-add-feed').click();
    await box.locator('#bbe-add-feed').click();
    const rows = box.locator('.bbe-feed-row');
    await rows.nth(1).locator('.bbe-feed-label').fill('Temporary');
    await rows.nth(1).locator('.bbe-feed-url').fill('https://feeds.example/temporary.ics');
    await rows.nth(2).locator('.bbe-feed-label').fill('Third feed');
    await rows.nth(2).locator('.bbe-feed-url').fill('https://feeds.example/third.ics');
    await rows.nth(0).locator('.bbe-sync-feed').click();
    check((await rows.nth(0).locator('.bbe-feed-status').innerText()).includes('Update the suite'), 'unsaved changes cannot be synced accidentally');
    await rows.nth(1).locator('.bbe-feed-remove').click();
    await rows.nth(1).locator('input[type="checkbox"]').uncheck();
    check(await box.locator('.bbe-feed-row').count() === 2, 'removing a middle row leaves the other rows');
    // The fixture proxy intercepts initial requests, but Playwright does not
    // re-intercept redirected requests. Check WordPress's redirect and load
    // the resulting edit screen explicitly.
    const [save] = await Promise.all([
        page.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/wp-admin/post.php'), { timeout: 30000 }),
        page.locator('#publish').click({ noWaitAfter: true }),
    ]);
    check(save.status() === 302 && (await save.headerValue('location')).includes('message=1'), 'suite save redirects successfully');
    await page.goto(origin + '/wp-admin/post.php?post=' + state.legacy_post + '&action=edit&message=1', { waitUntil: 'domcontentloaded' });
    check(await box.locator('.bbe-feed-row').count() === 2, 'saved feed rows persist');
    check((await box.locator('.bbe-feed-row').nth(1).locator('.bbe-feed-url').inputValue()).endsWith('/third.ics'), 'correct row survives removal');
    check(!(await box.locator('.bbe-feed-row').nth(1).locator('input[type="checkbox"]').isChecked()), 'checkbox indexes stay aligned after removal');
    check(await box.locator('.bbe-feed-row').nth(0).locator('input[type="checkbox"]').isChecked(), 'first feed remains active');

    await page.setViewportSize({ width: 390, height: 844 });
    const overflow = await box.locator('.bbe-mb-cal').evaluate(element => element.scrollWidth - element.clientWidth);
    check(overflow <= 2, 'suite controls fit a mobile viewport');
    await page.setViewportSize({ width: 1365, height: 900 });
    const oldPath = new URL(await box.locator('#bbe-export-url').inputValue()).pathname;
    page.once('dialog', dialog => dialog.accept());
    await box.locator('.bbe-regen-token').click();
    await page.waitForFunction(oldValue => document.querySelector('#bbe-export-url').value !== oldValue, firstUrl, { timeout: 30000 });
    const newPath = new URL(await box.locator('#bbe-export-url').inputValue()).pathname;
    check((await localRequest('GET', oldPath, { cookie: 'playground_auto_login_already_happened=1' })).status === 404, 'old path stops working after rotation');
    const oldQuery = '/?' + new URLSearchParams({ bbe_calendar: state.legacy_post, bbe_key: state.legacy_token, bbe_file: 'availability.ics' });
    check((await localRequest('GET', oldQuery, { cookie: 'playground_auto_login_already_happened=1' })).status === 404, 'old 1.5.5 query link stops working after rotation');
    check((await localRequest('GET', newPath, { cookie: 'playground_auto_login_already_happened=1' })).status === 200, 'new path works after rotation');

    await page.goto(origin + '/wp-admin/post.php?post=' + state.root_post + '&action=edit', { waitUntil: 'domcontentloaded' });
    const rootBox = page.locator('#bbe_calendar_connections');
    const rootUrl = await rootBox.locator('#bbe-export-url').inputValue();
    check(rootUrl.endsWith('/calendar/' + state.root_token + '.ics'), 'the original 1.5.1 token appears before rotation');
    page.once('dialog', dialog => dialog.accept());
    await rootBox.locator('.bbe-regen-token').click();
    await page.waitForFunction(oldValue => document.querySelector('#bbe-export-url').value !== oldValue, rootUrl, { timeout: 30000 });
    const rootNewPath = new URL(await rootBox.locator('#bbe-export-url').inputValue()).pathname;
    const rootOldPaths = [new URL(rootUrl).pathname, '/?bbe_ical=' + encodeURIComponent(state.root_token), '/?' + new URLSearchParams({ bbe_calendar: state.root_post, bbe_key: state.both_legacy_token, bbe_file: 'availability.ics' })];
    for (const path of rootOldPaths) {
        check((await localRequest('GET', path, { cookie: 'playground_auto_login_already_happened=1' })).status === 404, 'rotation invalidates an older root-suite URL');
    }
    check((await localRequest('GET', rootNewPath, { cookie: 'playground_auto_login_already_happened=1' })).status === 200, 'new root-suite path works after rotation');
    check(failures.length === 0, 'browser has no uncaught page or proxy errors: ' + failures.join('; '));
    await browser.close();
    console.log(`Browser: ${checks} assertions passed.`);
})().catch(error => {
    console.error('FAIL:', error.message);
    process.exit(1);
});
