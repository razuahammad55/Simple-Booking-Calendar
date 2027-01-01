/* Booking pagination checks against a disposable WordPress fixture. */
const fs = require('fs');
const http = require('http');
const { chromium } = require('playwright-core');

const host = process.env.WP_TEST_HOST;
const target = process.env.WP_PROXY_TARGET;
const statePath = process.env.BBE_PAGINATION_FIXTURE_STATE;
const loginToken = process.env.BBE_PAGINATION_LOGIN_TOKEN;
if (!host || !target || !statePath || !loginToken) {
    throw new Error('Set WP_TEST_HOST, WP_PROXY_TARGET, BBE_PAGINATION_FIXTURE_STATE and BBE_PAGINATION_LOGIN_TOKEN for a disposable site.');
}
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
const origin = 'https://' + host;
const ajaxReplies = [];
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
function bookingsUrl(overrides = {}) {
    return origin + '/wp-admin/admin.php?' + new URLSearchParams({
        page: 'bbe-bookings',
        s: state.marker,
        status: 'pending',
        property: String(state.property_a),
        date_from: state.date_from,
        date_to: state.date_to,
        orderby: 'created_at',
        order: 'DESC',
        ...overrides,
    });
}
async function rowIds(page) {
    return page.locator('.bbe-booking-row').evaluateAll(rows => rows.map(row => Number(row.dataset.id)));
}
async function go(page, url) {
    await page.goto(url, { waitUntil: 'load' });
}
async function navigate(page, selector) {
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }),
        page.locator(selector).click(),
    ]);
}
async function confirmAction(page, selector, action) {
    page.once('dialog', dialog => dialog.accept());
    const start = ajaxReplies.length;
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'load', timeout: 30000 }),
        page.locator(selector).click(),
    ]);
    const reply = ajaxReplies.slice(start).find(entry => entry.action === action);
    return reply ? reply.data : null;
}

(async () => {
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.CHROMIUM_PATH || undefined,
        args: process.env.BBE_CHROMIUM_ARGS ? JSON.parse(process.env.BBE_CHROMIUM_ARGS) : ['--no-sandbox', '--disable-dev-shm-usage'],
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
            if (url.pathname.endsWith('/admin-ajax.php') && request.method() === 'POST') {
                const action = new URLSearchParams(request.postData() || '').get('action');
                let data = null;
                try { data = JSON.parse(result.body.toString()); } catch (_) { /* Assertion reports an invalid reply. */ }
                ajaxReplies.push({ action, data });
            }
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
    // This endpoint is an intentionally temporary helper installed only on a
    // disposable fixture; it calls WordPress's real wp_set_auth_cookie().
    const login = await localRequest('GET', '/bbe-pagination-login.php', { 'x-bbe-test-token': loginToken });
    check(login.status === 200 && (login.headers['set-cookie'] || []).length > 0, 'disposable administrator login succeeds');
    await context.addCookies((login.headers['set-cookie'] || []).map(cookieObject));

    await go(page, bookingsUrl());
    check(await page.locator('h1').first().innerText() === 'Bookings', 'real bookings admin screen loads');
    check(await page.locator('.bbe-booking-row').count() === 25, 'first page displays 25 bookings');
    check(await page.locator('.bbe-booking-row').evaluateAll(rows => rows.every(row => {
        const buttons = row.querySelectorAll('.bbe-actions-cell button');
        return buttons.length === 1 && buttons[0].classList.contains('bbe-btn-view') && buttons[0].textContent.trim() === 'Booking Details';
    })), 'each Actions cell contains only Booking Details');
    check((await page.locator('.bbe-pagination-count').innerText()).trim() === 'Showing 1–25 of 55 bookings', 'first page displays the correct range');
    check((await page.locator('.bbe-pill-warn').innerText()).trim() === '55 awaiting review', 'pending badge counts the entire filtered result');
    check(await page.locator('nav.bbe-pagination').getAttribute('aria-label') === 'Booking pages', 'page links have an accessible navigation label');
    check(await page.locator('nav.bbe-pagination .current').getAttribute('aria-current') === 'page', 'current page is identified for assistive technology');
    const nextHref = await page.locator('nav.bbe-pagination a.next').getAttribute('href');
    const next = new URL(nextHref, origin);
    for (const [name, expected] of Object.entries({
        page: 'bbe-bookings', s: state.marker, status: 'pending', property: String(state.property_a),
        date_from: state.date_from, date_to: state.date_to, orderby: 'created_at', order: 'DESC', paged: '2',
    })) {
        check(next.searchParams.get(name) === expected, 'next link preserves ' + name + ', including special search characters');
    }
    const desktop = await page.locator('nav.bbe-pagination').evaluate(nav => {
        const table = document.querySelector('.bbe-bookings-table').getBoundingClientRect();
        const box = nav.getBoundingClientRect();
        const list = nav.querySelector('ul.page-numbers');
        const items = Array.from(list.querySelectorAll('a, span')).map(item => item.getBoundingClientRect().top);
        const current = nav.querySelector('.current');
        return { below: box.top >= table.bottom, display: getComputedStyle(list).display, height: list.getBoundingClientRect().height, items, color: getComputedStyle(current).backgroundColor };
    });
    check(desktop.below, 'navigation appears below the booking list');
    check(desktop.display === 'flex' && desktop.height <= 40 && new Set(desktop.items).size === 1, 'desktop page controls are laid out as a single row, not a bordered list');
    check(desktop.color === 'rgb(44, 59, 145)', 'the current page is visibly highlighted');
    await page.locator('nav.bbe-pagination a.next').focus();
    check(await page.evaluate(() => document.activeElement.matches('nav.bbe-pagination a.next')), 'page links can receive keyboard focus');

    const first = await rowIds(page);
    await navigate(page, 'nav.bbe-pagination a.next');
    check(new URL(page.url()).searchParams.get('paged') === '2', 'next opens page two');
    check((await page.locator('.bbe-pagination-count').innerText()).trim() === 'Showing 26–50 of 55 bookings', 'second page displays the correct range');
    check(await page.locator('input[name="s"]').inputValue() === state.marker && await page.locator('select[name="status"]').inputValue() === 'pending', 'search and status remain selected on page two');
    check(await page.locator('select[name="property"]').inputValue() === String(state.property_a) && await page.locator('input[name="date_from"]').inputValue() === state.date_from && await page.locator('input[name="date_to"]').inputValue() === state.date_to, 'suite and date filters remain selected on page two');
    const second = await rowIds(page);
    check(second.length === 25, 'second page displays 25 bookings');
    await navigate(page, 'nav.bbe-pagination a.next');
    const third = await rowIds(page);
    check(third.length === 5 && (await page.locator('.bbe-pagination-count').innerText()).trim() === 'Showing 51–55 of 55 bookings', 'last page displays the remaining five bookings');
    const all = first.concat(second, third);
    check(new Set(all).size === 55 && all.every((id, index) => index === 0 || all[index - 1] > id), 'all pages contain distinct bookings in stable newest-first order');
    check(await page.locator('nav.bbe-pagination a.next').count() === 0 && await page.locator('nav.bbe-pagination a.prev').count() === 1, 'last page offers previous but no nonexistent next page');
    await navigate(page, 'nav.bbe-pagination a.prev');
    check(JSON.stringify(await rowIds(page)) === JSON.stringify(second), 'previous returns to the same second page');

    for (const width of [375, 320]) {
        await page.setViewportSize({ width, height: 812 });
        const mobile = await page.locator('nav.bbe-pagination').evaluate(nav => {
            const navRect = nav.getBoundingClientRect();
            const links = Array.from(nav.querySelectorAll('a, span.page-numbers')).map(element => {
                const box = element.getBoundingClientRect();
                return { left: box.left, right: box.right, width: box.width, height: box.height };
            });
            return { left: navRect.left, right: navRect.right, viewport: window.innerWidth, links };
        });
        check(mobile.left >= 0 && mobile.right <= mobile.viewport + 1, width + 'px pagination fits within the viewport');
        check(mobile.links.every(link => link.left >= 0 && link.right <= mobile.viewport + 1 && link.width >= 30 && link.height >= 30), width + 'px page controls remain visible and tappable');
    }
    await page.setViewportSize({ width: 1365, height: 900 });

    await page.locator('select[name="status"]').selectOption('approved');
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }),
        page.locator('.bbe-bookings-filters button[type="submit"]').click(),
    ]);
    check(!new URL(page.url()).searchParams.has('paged') && await page.locator('.bbe-booking-row').count() === 5, 'changing a filter resets to the first page');
    check(await page.locator('nav.bbe-pagination').count() === 0, 'no navigation is shown for fewer than 25 matches');
    await go(page, bookingsUrl({ s: state.marker + ' no-such-booking', paged: '99' }));
    check((await page.locator('.bbe-empty').innerText()).includes('No bookings found'), 'empty filtered results are clearly identified');

    await go(page, bookingsUrl({ s: state.marker + ' Delete', paged: '2' }));
    check(await page.locator('.bbe-booking-row').count() === 1 && (await page.locator('.bbe-pagination-count').innerText()).includes('26–26 of 26'), 'deletion test starts with one booking on the last page');
    await page.locator('.bbe-booking-row .bbe-btn-view').click();
    await page.locator('#bbe-modal .bbe-details-table').waitFor({ timeout: 30000 });
    check(await page.locator('#bbe-modal .bbe-details-table').isVisible(), 'booking details remain available on the last page');
    await page.locator('#bbe-modal .bbe-details-more summary').click();
    const deleteResponse = await confirmAction(page, '#bbe-modal .bbe-btn-delete', 'bbe_delete_booking');
    check(deleteResponse && deleteResponse.success === true, 'real booking delete action succeeds');
    check(await page.locator('.bbe-booking-row').count() === 25 && (await page.locator('nav.bbe-pagination .current').innerText()).trim() === '1', 'deleting the last page falls back to the populated first page');
    check((await page.locator('.bbe-pagination-count').innerText()).trim() === 'Showing 1–25 of 25 bookings' && await page.locator('nav.bbe-pagination a.next').count() === 0, 'after deletion the single-page summary and controls are accurate');
    check(new URL(page.url()).searchParams.get('s') === state.marker + ' Delete' && new URL(page.url()).searchParams.get('status') === 'pending', 'deletion reload keeps the active filters');

    await go(page, bookingsUrl({ s: state.marker + ' Status', paged: '2' }));
    check(await page.locator('.bbe-booking-row').count() === 1, 'status-change test starts with one booking on the last page');
    await page.locator('.bbe-booking-row .bbe-btn-view').click();
    await page.locator('#bbe-modal .bbe-btn-reject').waitFor({ timeout: 30000 });
    const statusResponse = await confirmAction(page, '#bbe-modal .bbe-btn-reject', 'bbe_update_booking_status');
    check(statusResponse && statusResponse.success === true, 'real booking status action succeeds');
    check(await page.locator('.bbe-booking-row').count() === 25 && (await page.locator('nav.bbe-pagination .current').innerText()).trim() === '1', 'status change falls back to the populated first page');
    check((await page.locator('.bbe-pagination-count').innerText()).trim() === 'Showing 1–25 of 25 bookings' && await page.locator('nav.bbe-pagination a.next').count() === 0, 'status change updates page summary and navigation');
    await go(page, bookingsUrl({ s: state.marker + ' Status', status: 'rejected' }));
    check(await page.locator('.bbe-booking-row').count() === 1 && (await page.locator('.bbe-booking-row .bbe-status').innerText()).trim() === 'Rejected', 'changed booking remains reachable through its new status filter');

    const anonymous = await localRequest('GET', '/wp-admin/admin.php?page=bbe-bookings');
    check(anonymous.status === 302 && (anonymous.headers.location || '').includes('wp-login.php'), 'anonymous HTTP request is redirected to login');
    check(failures.length === 0, 'browser has no uncaught page or proxy errors: ' + failures.join('; '));
    await browser.close();
    console.log(`Booking pagination browser: ${checks} assertions passed.`);
})().catch(error => {
    console.error('FAIL:', error.stack || error.message);
    process.exit(1);
});
