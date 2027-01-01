/* Shared admin header checks against a disposable WordPress fixture. */
const fs = require('fs');
const http = require('http');
const { chromium } = require('playwright-core');

const host = process.env.WP_TEST_HOST;
const target = process.env.WP_PROXY_TARGET;
const statePath = process.env.BBE_HEADER_FIXTURE_STATE;
const loginToken = process.env.BBE_PAGINATION_LOGIN_TOKEN;
if (!host || !target || !statePath || !loginToken) {
    throw new Error('Set WP_TEST_HOST, WP_PROXY_TARGET, BBE_HEADER_FIXTURE_STATE and BBE_PAGINATION_LOGIN_TOKEN for a disposable site.');
}
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
const origin = 'https://' + host;
const pages = [
    ['bbe-bookings', 'Bookings'],
    ['bbe-calendar', 'Calendar'],
    ['bbe-calendar-sync', 'iCal Sync'],
    ['bbe-settings', 'Settings'],
];
let checks = 0;
function check(value, message) {
    checks++;
    if (!value) throw new Error(message);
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
function adminUrl(page) {
    return origin + '/wp-admin/admin.php?' + new URLSearchParams({ page });
}
async function go(page, url) {
    await page.goto(url, { waitUntil: 'load', timeout: 45000 });
}
async function followNav(page, slug) {
    await Promise.all([
        page.waitForURL(url => url.searchParams.get('page') === slug, { timeout: 45000 }),
        page.locator(`.bbe-admin-nav a[href$="page=${slug}"]`).click(),
    ]);
    await page.waitForLoadState('load');
}
async function assertHeader(page, slug, label, configured = true) {
    const header = page.locator('.bbe-admin-header');
    const nav = page.locator('nav.bbe-admin-nav');
    check(await header.count() === 1 && await nav.count() === 1, label + ' has a single shared header and navigation');
    check((await header.locator('.bbe-admin-brand-name').innerText()).trim() === 'Bluebird Booking', label + ' shows the brand');
    check((await header.locator('.bbe-admin-version').innerText()).trim() === 'v' + state.version, label + ' shows the installed version');
    check((await header.locator('.bbe-admin-description').innerText()).includes('Suite reservations and booking requests for Bluebird Estate.'), label + ' shows the plugin description');
    check((await header.evaluate(element => getComputedStyle(element).backgroundImage)).includes('linear-gradient'), label + ' has a gradient header');
    check(await nav.locator('a').count() === 4 && await nav.locator('a[aria-current="page"]').count() === 1, label + ' has four links and one current page');
    const active = nav.locator('a[aria-current="page"]');
    check((await active.getAttribute('href')).includes('page=' + slug), label + ' marks its own link current');
    const currentColors = await active.evaluate(element => ({ foreground: getComputedStyle(element).color, background: getComputedStyle(element).backgroundColor }));
    check(currentColors.foreground === 'rgb(255, 255, 255)' && currentColors.background !== 'rgba(0, 0, 0, 0)', label + ' visibly highlights its active link');
    const badge = header.locator('.bbe-admin-sync');
    check(await badge.evaluate((element, expected) => element.classList.contains(expected ? 'is-configured' : 'is-empty'), configured), label + ' shows the correct sync class');
    check((await badge.locator('.bbe-admin-sync-text').innerText()).trim() === (configured ? 'Not synced yet' : 'No sync'), label + ' uses truthful sync wording');
    check(await badge.evaluate(element => element.tagName === 'SPAN' && element.getAttribute('role') === 'status' && !element.closest('a, button')), label + ' presents sync as a noninteractive status');
    check((await badge.getAttribute('title')).includes(configured ? 'may be paused or need attention' : 'No calendar import'), label + ' explains the sync state accessibly');
    check(await badge.locator('.bbe-admin-sync-dot').evaluate((dot, expected) => getComputedStyle(dot).backgroundColor === (expected ? 'rgb(143, 224, 176)' : 'rgb(187, 193, 206)'), configured), label + ' uses a green or gray dot');
    check((await nav.locator('.bbe-admin-nav-count').innerText()).trim() === String(state.pending_count), label + ' shows the global pending count');
    check((await nav.locator('a').first().textContent()).includes('awaiting review'), label + ' gives the pending count a screen-reader meaning');
}
async function assertLayout(page, width) {
    const data = await page.evaluate(() => {
        const header = document.querySelector('.bbe-admin-header');
        const nav = document.querySelector('.bbe-admin-nav');
        const links = [...nav.querySelectorAll('a')];
        const box = element => {
            const rect = element.getBoundingClientRect();
            return { left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom, width: rect.width, height: rect.height };
        };
        return {
            header: box(header), nav: box(nav), brand: box(header.querySelector('.bbe-admin-brand')),
            actions: box(header.querySelector('.bbe-admin-header-actions')),
            links: links.map(box),
            labels: links.map(link => {
                const label = link.querySelector('svg + span');
                const badge = link.querySelector('.bbe-admin-nav-count');
                return { text: label.textContent, height: label.getBoundingClientRect().height, width: label.getBoundingClientRect().width, lineHeight: parseFloat(getComputedStyle(label).lineHeight), linkWidth: link.getBoundingClientRect().width, gap: getComputedStyle(link).gap, badgeWidth: badge && badge.getBoundingClientRect().width };
            }),
            navScroll: nav.scrollWidth, navWidth: nav.clientWidth,
            headerScroll: header.scrollWidth, headerWidth: header.clientWidth,
            brandFont: parseFloat(getComputedStyle(header.querySelector('.bbe-admin-brand-name')).fontSize),
            columns: getComputedStyle(nav).gridTemplateColumns.split(' ').length,
        };
    });
    const insideViewport = rect => rect.left >= -1 && rect.right <= width + 1 && rect.width > 0 && rect.height > 0;
    const overlap = (a, b) => a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1;
    check(insideViewport(data.header) && insideViewport(data.nav), width + 'px header and navigation fit the viewport');
    check(data.headerScroll <= data.headerWidth + 1 && data.navScroll <= data.navWidth + 1, width + 'px header and navigation do not overflow');
    check(!overlap(data.brand, data.actions), width + 'px brand and actions do not overlap');
    check(data.links.every(insideViewport), width + 'px all four links fit in the viewport');
    check(data.links.every((link, index) => data.links.slice(index + 1).every(other => !overlap(link, other))), width + 'px navigation targets do not overlap');
    check(data.links.every(link => link.height >= 44), width + 'px navigation targets are at least 44px tall');
    check(data.labels.every(label => label.height <= label.lineHeight * 1.1), width + 'px English navigation labels do not break across lines: ' + JSON.stringify(data.labels));
    check(data.columns === (width <= 680 ? 2 : 4), width + 'px uses the intended responsive navigation layout');
    if (width === 1440) {
        check(data.header.height <= 96 && data.nav.height <= 58 && data.brandFont === 30, 'desktop header and navigation are compact with a 30px brand name');
    }
    if (width === 320) check(data.brandFont <= 26, 'the brand name scales down on small screens');
}

(async () => {
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.CHROMIUM_PATH || undefined,
        args: process.env.BBE_CHROMIUM_ARGS ? JSON.parse(process.env.BBE_CHROMIUM_ARGS) : ['--no-sandbox', '--disable-dev-shm-usage'],
    });
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const failures = [];
    const editorPosts = [];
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
            // The local routing adapter cannot re-intercept a form's redirect.
            // Keep the real WordPress POST/redirect result, then navigate
            // explicitly to the next page instead of leaving the sandbox.
            if (request.isNavigationRequest() && request.method() === 'POST' && url.pathname.endsWith('/wp-admin/post.php') && result.status >= 300 && result.status < 400) {
                editorPosts.push(result.status);
                await route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>Suite saved</title>' });
                return;
            }
            const responseHeaders = {};
            for (const [key, value] of Object.entries(result.headers)) {
                if (key !== 'set-cookie' && key !== 'transfer-encoding' && value !== undefined) {
                    responseHeaders[key] = Array.isArray(value) ? value.join(', ') : value;
                }
            }
            await route.fulfill({ status: result.status, headers: responseHeaders, body: result.body });
        } catch (error) {
            if (!/aborted|cancelled|closed|disposed|invalid interception/i.test(error.message)) failures.push(error.message);
            try { await route.abort(); } catch (_) { /* Request already cancelled. */ }
        }
    });
    const page = await context.newPage();
    page.on('pageerror', error => failures.push(error.message));
    const login = await localRequest('GET', '/bbe-pagination-login.php', { 'x-bbe-test-token': loginToken });
    check(login.status === 200 && (login.headers['set-cookie'] || []).length > 0, 'disposable administrator login succeeds');
    await context.addCookies((login.headers['set-cookie'] || []).map(cookieObject));

    await go(page, adminUrl('bbe-bookings'));
    for (const [slug, label] of pages) {
        if (slug !== 'bbe-bookings') await followNav(page, slug);
        await assertHeader(page, slug, label);
        check((await page.locator('h1').first().innerText()).trim() === label, label + ' retains its page heading');
    }

    // Keyboard navigation is ordinary page navigation, not a simulated ARIA tab widget.
    const nav = page.locator('.bbe-admin-nav');
    await nav.locator('a').first().focus();
    await page.keyboard.press('Tab');
    check(await nav.locator('a').nth(1).evaluate(element => element === document.activeElement), 'Tab moves between navigation links');
    check(await nav.locator('a').nth(1).evaluate(element => {
        const style = getComputedStyle(element);
        return style.borderRadius !== '0px' && (style.outlineStyle !== 'none' || style.boxShadow !== 'none');
    }), 'keyboard focus remains visible and rounded');
    await Promise.all([
        page.waitForURL(url => url.searchParams.get('page') === 'bbe-calendar', { timeout: 45000 }),
        page.keyboard.press('Enter'),
    ]);
    await page.waitForLoadState('load');
    check(await nav.locator('a[aria-current="page"]').evaluate(element => element.textContent.includes('Calendar')), 'Enter follows a focused navigation link');
    const currentTab = nav.locator('a[aria-current="page"]');
    await currentTab.evaluate(element => element.addEventListener('click', event => event.preventDefault(), { once: true }));
    await currentTab.click();
    check(await currentTab.evaluate(element => {
        const style = getComputedStyle(element);
        return parseFloat(style.borderRadius) >= 20 && style.outlineStyle === 'none' && style.boxShadow === 'none';
    }), 'pointer focus leaves the active tab rounded without a square border');
    await page.emulateMedia({ forcedColors: 'active' });
    await currentTab.focus();
    check(await currentTab.evaluate(element => getComputedStyle(element).outlineStyle !== 'none'), 'keyboard focus remains visible in forced-colors mode');
    await page.emulateMedia({ forcedColors: 'none' });

    // Existing page controls still work beneath the new shared chrome.
    check(await page.locator('#bbe-block-trigger').count() === 1 && await page.locator('#bbe-cal-wrap').count() === 1, 'calendar and block controls remain present');
    await page.locator('#bbe-manual-blocks-trigger').click();
    check(await page.locator('#bbe-modal').isVisible(), 'calendar blocked-dates dialog still opens');
    await page.keyboard.press('Escape');
    check(await page.locator('#bbe-modal').isHidden(), 'calendar dialog still closes with Escape');
    await go(page, adminUrl('bbe-calendar-sync'));
    await page.locator('#bbe-sync-all').click();
    check((await page.locator('#bbe-sync-all-result').innerText()).includes('No active calendars'), 'sync-all still handles paused connections');
    await go(page, adminUrl('bbe-settings'));
    check(await page.locator('form.bbe-settings-form input[name="check_in_time"]').count() === 1 && await page.locator('input[name="brand_accent"]').count() === 1, 'settings controls remain available');
    await go(page, adminUrl('bbe-bookings'));
    check(await page.locator('.bbe-booking-row').count() === 3, 'bookings are still displayed');
    check(await page.locator('.bbe-page-head .bbe-head-actions a').count() === 1 && (await page.locator('.bbe-page-head .bbe-head-actions').innerText()).includes('Open calendar'), 'duplicate Manage Suites button is removed without removing Open calendar');
    check(await page.locator('.bbe-actions-cell').evaluateAll(cells => cells.every(cell => cell.querySelectorAll('button').length === 1 && cell.textContent.trim() === 'Booking Details')), 'booking actions contain only Booking Details');
    check(await page.locator('.bbe-btn-view').first().evaluate(button => {
        const bg = getComputedStyle(button).backgroundColor.match(/\d+/g).map(Number);
        return bg.length >= 3 && bg.slice(0, 3).every(channel => channel >= 220) && bg.slice(0, 3).some(channel => channel < 255);
    }), 'Booking Details has a very light brand-colored background');
    await page.locator(`.bbe-booking-row[data-id="${state.booking_ids[0]}"] .bbe-btn-view`).click();
    await page.locator('#bbe-booking-modal-title').filter({ hasText: 'Header Fixture Guest' }).waitFor({ state: 'visible', timeout: 45000 });
    check((await page.locator('#bbe-booking-modal-title').innerText()).includes('Header Fixture Guest'), 'booking details still load in the modal');
    check(await page.locator('.bbe-submission').evaluate(element => !element.open), 'Device & IP is collapsed by default');
    check(await page.locator('.bbe-btn-delete .bbe-delete-icon').count() === 1, 'delete action includes a cross icon');
    await page.keyboard.press('Escape');
    check(await page.locator('#bbe-modal').isHidden(), 'booking modal still closes with Escape');

    for (const width of [1440, 782, 680, 600, 375, 320]) {
        await page.setViewportSize({ width, height: 1000 });
        await assertLayout(page, width);
        if (process.env.BBE_HEADER_SCREENSHOTS_DIR && (width === 1440 || width === 320)) {
            fs.mkdirSync(process.env.BBE_HEADER_SCREENSHOTS_DIR, { recursive: true });
            await page.screenshot({ path: `${process.env.BBE_HEADER_SCREENSHOTS_DIR}/admin-${width}.png`, fullPage: false });
        }
    }
    // The PHP integration test verifies the real 99+ cap and full accessible
    // count; check that its longest visible badge also fits at phone width.
    await page.locator('.bbe-admin-nav-count').evaluate(element => { element.textContent = '99+'; });
    await assertLayout(page, 320);
    await page.setViewportSize({ width: 1440, height: 1000 });

    // Exercise the real suite editor: remove the only URL, then add a paused one.
    await Promise.all([
        page.waitForURL(url => url.pathname.endsWith('/edit.php') && url.searchParams.get('post_type') === 'bbe_suite', { timeout: 45000 }),
        page.locator('.bbe-admin-manage').click(),
    ]);
    check(await page.locator('.bbe-admin-header').count() === 0, 'Manage Suites opens the suite list without adding chrome to unrelated screens');
    const editUrl = origin + '/wp-admin/post.php?' + new URLSearchParams({ post: String(state.post_id), action: 'edit' });
    await go(page, editUrl);
    check((await page.locator('#bbe-feeds input.bbe-feed-url').first().inputValue()).includes('private.ics'), 'suite editor contains the paused import');
    page.once('dialog', dialog => dialog.accept());
    await page.locator('#bbe-feeds .bbe-feed-remove').first().click();
    check((await page.locator('#bbe-feeds input.bbe-feed-url').first().inputValue()) === '', 'removing the connection clears the editor row');
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'load', timeout: 45000 }),
        page.locator('#publish').click(),
    ]);
    check(editorPosts.length === 1, 'WordPress accepted the suite connection removal');
    await go(page, adminUrl('bbe-bookings'));
    await assertHeader(page, 'bbe-bookings', 'Bookings after disconnect', false);

    await go(page, editUrl);
    await page.locator('#bbe-feeds input.bbe-feed-label').first().fill('Browser fixture');
    await page.locator('#bbe-feeds input.bbe-feed-url').first().fill('https://feeds.example.test/browser.ics');
    await page.locator('#bbe-feeds input[type="checkbox"]').first().uncheck();
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'load', timeout: 45000 }),
        page.locator('#publish').click(),
    ]);
    check(editorPosts.length === 2, 'WordPress accepted the new paused connection');
    await go(page, adminUrl('bbe-calendar'));
    await assertHeader(page, 'bbe-calendar', 'Calendar after reconnect', true);

    // Simulate sync responses to check the live label without external traffic.
    await page.addInitScript(() => {
        const realNow = Date.now.bind(Date);
        window.__bbeClockOffset = 0;
        Date.now = () => realNow() + window.__bbeClockOffset;
        const originalInterval = window.setInterval;
        window.setInterval = (callback, delay, ...args) => {
            if (callback && callback.name === 'updateHeaderSyncLabel') window.__bbeSyncTick = callback;
            return originalInterval(callback, delay, ...args);
        };
    });
    await go(page, adminUrl('bbe-calendar-sync'));
    await page.locator('.bbe-feed-line').first().evaluate(element => element.classList.add('bbe-sync-job'));
    let simulateSuccess = false;
    await page.route('**/wp-admin/admin-ajax.php', async route => {
        const action = new URLSearchParams(route.request().postData() || '').get('action');
        if (action !== 'bbe_ical_sync_feed') return route.fallback();
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: simulateSuccess, data: { message: simulateSuccess ? 'Synced' : 'Failed' } }) });
    });
    await page.locator('#bbe-sync-all').click();
    await page.locator('#bbe-sync-all-result').filter({ hasText: '1 failed' }).waitFor();
    check((await page.locator('.bbe-admin-sync-text').innerText()).trim() === 'Not synced yet', 'a failed sync does not update the header time');
    simulateSuccess = true;
    await page.locator('#bbe-sync-all').click();
    await page.locator('#bbe-sync-all-result').filter({ hasText: '1 synchronized' }).waitFor();
    check((await page.locator('.bbe-admin-sync-text').innerText()).trim() === 'Last synced just now', 'a successful sync updates the header immediately');
    await page.evaluate(() => { window.__bbeClockOffset = 125000; window.__bbeSyncTick(); });
    check((await page.locator('.bbe-admin-sync-text').innerText()).includes('2 minutes ago'), 'the elapsed sync label advances while the page remains open');
    simulateSuccess = false;
    await page.locator('#bbe-sync-all').click();
    await page.locator('#bbe-sync-all-result').filter({ hasText: '1 failed' }).waitFor();
    check((await page.locator('.bbe-admin-sync-text').innerText()).includes('2 minutes ago'), 'a later failed sync does not reset the last successful age');
    simulateSuccess = true;

    // Older browsers without RelativeTimeFormat must not remain at "just now".
    await page.addInitScript(() => { Intl.RelativeTimeFormat = undefined; });
    await go(page, adminUrl('bbe-calendar-sync'));
    check(await page.evaluate(() => typeof Intl.RelativeTimeFormat === 'undefined'), 'relative-time fallback is exercised without browser support');
    await page.locator('.bbe-feed-line').first().evaluate(element => element.classList.add('bbe-sync-job'));
    await page.locator('#bbe-sync-all').click();
    await page.locator('#bbe-sync-all-result').filter({ hasText: '1 synchronized' }).waitFor();
    const fallbackAges = [
        [60000, '1 minute ago'], [125000, '2 minutes ago'],
        [3600000, '1 hour ago'], [7200000, '2 hours ago'],
        [86400000, '1 day ago'], [2 * 86400000, '2 days ago'],
        [7 * 86400000, '1 week ago'], [14 * 86400000, '2 weeks ago'],
        [30 * 86400000, '1 month ago'], [60 * 86400000, '2 months ago'],
        [365 * 86400000, '1 year ago'], [730 * 86400000, '2 years ago'],
    ];
    for (const [offset, expected] of fallbackAges) {
        await page.evaluate(value => { window.__bbeClockOffset = value; window.__bbeSyncTick(); }, offset);
        check((await page.locator('.bbe-admin-sync-text').innerText()).trim() === 'Last synced ' + expected, 'fallback reports ' + expected);
    }
    for (const width of [375, 320]) {
        await page.setViewportSize({ width, height: 1000 });
        await assertLayout(page, width);
        const statusBox = await page.locator('.bbe-admin-sync').boundingBox();
        check(statusBox && statusBox.x >= 0 && statusBox.x + statusBox.width <= width + 1, width + 'px keeps an older sync label visible');
    }
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.evaluate(() => {
        window.wp.i18n.resetLocaleData({
            '': { plural_forms: number => number === 1 ? 0 : number === 2 ? 1 : 2 },
            '%s minute ago': ['%s translated singular', '%s translated dual', '%s translated plural'],
        }, 'bluebird-booking');
        window.__bbeClockOffset = 180000;
        window.__bbeSyncTick();
    });
    const translatedLabel = (await page.locator('.bbe-admin-sync-text').innerText()).trim();
    check(translatedLabel === 'Last synced 3 translated plural', 'fallback uses the locale’s plural rule and translation: ' + translatedLabel);

    const anonymous = await localRequest('GET', '/wp-admin/admin.php?page=bbe-bookings');
    check(anonymous.status === 302 && (anonymous.headers.location || '').includes('wp-login.php'), 'anonymous visitors still require admin login');
    check(failures.length === 0, 'no uncaught page or proxy errors: ' + failures.join('; '));
    await browser.close();
    console.log(`Admin header browser: ${checks} assertions passed.`);
})().catch(error => {
    console.error('FAIL:', error.stack || error.message);
    process.exit(1);
});
