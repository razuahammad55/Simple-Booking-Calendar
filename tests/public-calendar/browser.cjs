/* End-to-end checks against a disposable WordPress site. Requires Playwright Core. */
const fs = require('fs');
const http = require('http');
const { chromium } = require('playwright-core');

const host = process.env.WP_TEST_HOST;
const target = process.env.WP_PROXY_TARGET;
const tokenFile = process.env.BBE_FIXTURE_TOKEN_FILE;
if (!host || !target || !tokenFile) {
    throw new Error('Set WP_TEST_HOST, WP_PROXY_TARGET and BBE_FIXTURE_TOKEN_FILE for a disposable site.');
}
const token = fs.readFileSync(tokenFile, 'utf8').trim();
const origin = 'https://' + host;
const fixtureHeaders = { cookie: 'playground_auto_login_already_happened=1', 'x-bbe-fixture': token };
let checks = 0;
function check(value, message) {
    checks++;
    if (!value) throw new Error('Assertion ' + checks + ': ' + message);
}
function request(method, path, headers = {}, body) {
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
async function fixture(mode, params = {}) {
    const query = new URLSearchParams({ mode, ...params });
    const response = await request('GET', '/bbe-public-fixture.php?' + query, fixtureHeaders);
    const value = JSON.parse(response.body.toString());
    if (response.status !== 200 || !value.success) throw new Error('Fixture failed: ' + response.body.toString());
    return { value: value.data, headers: response.headers };
}
async function post(data, cookie = fixtureHeaders.cookie) {
    const response = await request('POST', '/wp-admin/admin-ajax.php', {
        cookie, 'content-type': 'application/x-www-form-urlencoded; charset=UTF-8',
    }, new URLSearchParams(data).toString());
    return response;
}
function asJson(response) { return JSON.parse(response.body.toString()); }
function deferred() {
    let resolve;
    const promise = new Promise(done => { resolve = done; });
    return { promise, resolve };
}
function cookieObject(raw) {
    const parts = raw.split(';').map(part => part.trim());
    const split = parts[0].indexOf('=');
    const cookie = { name: parts[0].slice(0, split), value: parts[0].slice(split + 1), domain: host, path: '/', secure: true };
    for (const part of parts.slice(1)) {
        const index = part.indexOf('=');
        const key = (index < 0 ? part : part.slice(0, index)).toLowerCase();
        const value = index < 0 ? '' : part.slice(index + 1);
        if (key === 'path') cookie.path = value;
        if (key === 'httponly') cookie.httpOnly = true;
    }
    return cookie;
}
function actionInfo(contentType, body) {
    const raw = body ? body.toString() : '';
    if (contentType.includes('multipart/form-data')) {
        const value = name => {
            const match = raw.match(new RegExp('name="' + name + '"\\r\\n\\r\\n([^\\r]*)'));
            return match ? match[1] : '';
        };
        return { action: value('action'), suite: value('suite'), multipart: true };
    }
    const values = new URLSearchParams(raw);
    return { action: values.get('action'), suite: values.get('suite'), year: Number(values.get('year')), month: Number(values.get('month')), multipart: false };
}
function corruptNonce(body, multipart) {
    if (multipart) {
        return Buffer.from(body.toString().replace(/(name="nonce"\r\n\r\n)[^\r]*/, '$1expired-fixture-nonce'));
    }
    const values = new URLSearchParams(body.toString());
    values.set('nonce', 'expired-fixture-nonce');
    return Buffer.from(values.toString());
}
function shift(year, month, offset) {
    const date = new Date(Date.UTC(year, month - 1 + offset, 1));
    return [date.getUTCFullYear(), date.getUTCMonth() + 1];
}
function monthPrefix(year, month) { return year + '-' + String(month).padStart(2, '0') + '-'; }
async function installProxy(context, options = {}) {
    options.events = [];
    options.failures = [];
    await context.addCookies([{ name: 'playground_auto_login_already_happened', value: '1', domain: host, path: '/', secure: true }]);
    await context.route('**/*', async route => {
        const req = route.request();
        const url = new URL(req.url());
        if (url.host !== host) return route.abort();
        try {
            const headers = await req.allHeaders();
            delete headers.host;
            delete headers['content-length'];
            let body = req.postDataBuffer();
            const isAjax = url.pathname === '/wp-admin/admin-ajax.php' && req.method() === 'POST';
            const info = isAjax ? actionInfo(headers['content-type'] || '', body) : {};
            const event = { ...info };
            if (isAjax) options.events.push(event);

            if (options.cachedHtml && req.isNavigationRequest() && url.pathname === options.cachedPath) {
                return route.fulfill({ status: 200, contentType: 'text/html; charset=UTF-8', body: options.cachedHtml });
            }
            if (url.pathname.endsWith('/public/js/frontend.js') && options.holdScript) {
                const hold = options.holdScript;
                options.holdScript = null;
                hold.entered.resolve();
                await hold.release.promise;
            }
            if (info.action === 'bbe_calendar_context' && options.failContext) {
                options.failContext--;
                event.status = 503;
                return route.fulfill({ status: 503, body: 'Fixture outage' });
            }
            if (info.action === 'bbe_get_calendar' && options.failMonth) {
                options.failMonth--;
                event.status = 503;
                return route.fulfill({ status: 503, body: 'Fixture outage' });
            }
            if (info.action === 'bbe_check_availability' && options.failAvailability) {
                options.failAvailability--;
                event.status = 503;
                return route.fulfill({ status: 503, body: 'Fixture outage' });
            }
            if (info.action === 'bbe_get_calendar' && options.expireMonth) {
                options.expireMonth--;
                body = corruptNonce(body, false);
                event.corrupted = true;
            }
            if (info.action === 'bbe_submit_booking' && options.expireSubmit) {
                options.expireSubmit--;
                body = corruptNonce(body, info.multipart);
                event.corrupted = true;
            }
            const response = await request(req.method(), url.pathname + url.search, headers, body);
            event.status = response.status;
            if (info.action === 'bbe_calendar_context' && options.overrideContext && response.status === 200) {
                const value = asJson(response);
                Object.assign(value.data, options.overrideContext);
                response.body = Buffer.from(JSON.stringify(value));
                options.overrideContext = null;
            }
            const cookieHeaders = response.headers['set-cookie'] || [];
            if (cookieHeaders.length) await context.addCookies(cookieHeaders.map(cookieObject));

            if (info.action === 'bbe_calendar_context' && options.holdContext) {
                const hold = options.holdContext;
                options.holdContext = null;
                hold.entered.resolve();
                await hold.release.promise;
            }
            if (info.action === 'bbe_get_calendar' && options.holdMonth && options.holdMonth.match(info)) {
                const hold = options.holdMonth;
                options.holdMonth = null;
                hold.entered.resolve();
                await hold.release.promise;
            }
            if (info.action === 'bbe_check_availability' && options.holdAvailability) {
                const hold = options.holdAvailability;
                options.holdAvailability = null;
                hold.entered.resolve();
                await hold.release.promise;
            }
            if (info.action === 'bbe_submit_booking' && options.dropSubmitResponse) {
                options.dropSubmitResponse--;
                event.dropped = true;
                return route.fulfill({ status: 503, body: 'Response lost after the server processed the request' });
            }
            const responseHeaders = {};
            for (const [key, value] of Object.entries(response.headers)) {
                if (key !== 'set-cookie' && key !== 'transfer-encoding' && value !== undefined) {
                    responseHeaders[key] = Array.isArray(value) ? value.join(', ') : value;
                }
            }
            await route.fulfill({ status: response.status, headers: responseHeaders, body: response.body });
        } catch (error) {
            if (!/closed|interrupted|already handled/i.test(error.message)) options.failures.push(error.message);
            await route.abort().catch(() => {});
        }
    });
    return options;
}
async function newPage(browser, options = {}) {
    const context = await browser.newContext({ viewport: { width: 1365, height: 900 }, timezoneId: 'America/Adak' });
    await installProxy(context, options);
    if (options.noPrefetch) {
        await context.addInitScript(() => { window.requestIdleCallback = function () { return 0; }; });
    }
    const page = await context.newPage();
    page.on('pageerror', error => options.failures.push(error.message));
    return { page, context, options };
}
async function waitMonth(page, year, month) {
    await page.waitForFunction(({ year, month, prefix }) => {
        const root = document.querySelector('.bbe-booking');
        const body = root && root.querySelector('.bbe-cal-body');
        return root && Number(root.dataset.year) === year && Number(root.dataset.month) === month &&
            body && body.getAttribute('aria-busy') === 'false' && !!body.querySelector('[data-date^="' + prefix + '"]');
    }, { year, month, prefix: monthPrefix(year, month) }, { timeout: 45000 });
}
async function assertSquares(page, viewport, label) {
    await page.setViewportSize(viewport);
    const measure = await page.locator('.bbe-calendar .bbe-cal-cell[data-date] .bbe-day').evaluateAll(nodes => {
        const rects = nodes.map(node => node.getBoundingClientRect());
        return { count: rects.length, largestDifference: Math.max(...rects.map(rect => Math.abs(rect.width - rect.height))) };
    });
    check(measure.count >= 28 && measure.largestDifference < 0.8, label + ' date cells are square (difference ' + measure.largestDifference + ')');
    const overflow = await page.locator('.bbe-booking').evaluate(node => node.scrollWidth - node.clientWidth);
    check(overflow <= 2, label + ' widget has no horizontal overflow (' + overflow + ')');
}

(async () => {
    const state = (await fixture('state')).value;
    const suiteA = state.properties.A.key;
    const suiteB = state.properties.B.key;
    const [prevY, prevM] = shift(state.year, state.month, -1);
    const [nextY, nextM] = shift(state.year, state.month, 1);
    const ctx = await post({ action: 'bbe_calendar_context', suite: suiteA });
    check(ctx.status === 200 && /no-store/i.test(ctx.headers['cache-control'] || ''), 'public context cannot be cached');
    const initial = asJson(ctx).data;
    check(initial.year === state.year && initial.month === state.month, 'current month comes from WordPress site time');
    check(initial.html.includes('is-today') && initial.html.includes('data-date="' + state.today + '"'), 'today uses the site timezone');
    check(!initial.html.includes('Private fixture note'), 'public month does not disclose private block notes');
    check(initial.firstDay === 1, 'context includes the configured first weekday');
    check((await post({ action: 'bbe_get_calendar', nonce: 'expired-fixture-nonce', suite: suiteA, year: state.year, month: state.month })).status === 403, 'month endpoint rejects an invalid nonce');
    check((await post({ action: 'bbe_check_availability', nonce: 'invalid', suite: suiteA })).status === 403, 'availability validation still requires a nonce');
    check((await post({ action: 'bbe_submit_booking', nonce: 'invalid', suite: suiteA })).status === 403, 'booking submission still requires a nonce');
    const missingSuite = 'no-longer-existing-suite-fixture';
    check(asJson(await post({ action: 'bbe_calendar_context', suite: missingSuite })).success === false, 'cached missing suite cannot silently load the default suite');
    check(asJson(await post({ action: 'bbe_get_calendar', nonce: initial.nonce, suite: missingSuite })).success === false, 'missing suite cannot navigate another suite calendar');
    check(asJson(await post({ action: 'bbe_check_availability', nonce: initial.nonce, suite: missingSuite, check_in: state.booking_in, check_out: state.booking_out })).success === false, 'missing suite cannot validate another suite availability');
    const countBeforeMissing = (await fixture('booking-count')).value.count;
    const missingBooking = asJson(await post({ action: 'bbe_submit_booking', nonce: initial.nonce, suite: missingSuite,
        guest_name: 'Calendar Fixture', guest_email: 'calendar-fixture@example.test', guest_phone: '555-0100',
        guest_count: '1', check_in: state.booking_in, check_out: state.booking_out }));
    check(missingBooking.success === false && (await fixture('booking-count')).value.count === countBeforeMissing, 'missing suite cannot create a booking on the default suite');
    const prevResponse = await post({ action: 'bbe_get_calendar', nonce: initial.nonce, suite: suiteA, year: prevY, month: prevM });
    const previous = asJson(prevResponse).data;
    check(prevResponse.status === 200 && previous.year === prevY && previous.month === prevM, 'guest can load a month with a fresh nonce');
    const rawPage = await request('GET', state.single_path, { cookie: fixtureHeaders.cookie });
    let cached = rawPage.body.toString();
    check(rawPage.status === 200 && cached.includes('data-year="' + state.year + '"') && cached.includes('data-month="' + state.month + '"'), 'initial server render starts on the current month even with the legacy next-month option');
    cached = cached.replace(/data-year="\d+"\s+data-month="\d+"/, 'data-year="' + prevY + '"\n     data-month="' + prevM + '"');
    cached = cached.replace(/(<h3 class="bbe-cal-month" id="bbe-cal-month"[^>]*>[\s\S]*?<noscript>)[^<]*(<\/noscript>)/, '$1' + previous.title + '$2');
    check(cached.includes(initial.html), 'cached page contains the original server-rendered grid');
    cached = cached.replace(initial.html, previous.html);
    cached = cached.replace(/("nonce":")[^"]+(")/, '$1expired-fixture-nonce$2');
    cached = cached.replace('</head>', '<script>window.requestIdleCallback = function () { return 0; };</script></head>');
    check(cached.includes(previous.title) && cached.includes('expired-fixture-nonce'), 'fixture represents a cached previous month and expired nonce');
    const bodyStart = cached.indexOf('<div class="bbe-cal-body" id="bbe-cal-body"');
    const watermark = cached.indexOf('                <div class="bbe-cal-watermark"', bodyStart);
    check(bodyStart >= 0 && watermark > bodyStart, 'legacy cached markup can be constructed');
    let legacy = cached.slice(0, bodyStart) + '<div class="bbe-cal-body" id="bbe-cal-body">' + previous.html +
        '<div class="bbe-cal-loading" id="bbe-cal-loading" hidden></div></div>\n                </div>\n\n' + cached.slice(watermark);
    legacy = legacy.replace(/(<h3 class="bbe-cal-month" id="bbe-cal-month"[^>]*>)[\s\S]*?<\/h3>/, '$1' + previous.title + '</h3>');
    legacy = legacy.replace(/<button type="button" class="bbe-cal-retry" hidden>[^<]*<\/button>/, '');
    check(!legacy.includes('class="bbe-cal-retry"') && legacy.includes(previous.title), 'legacy page has old month markup and no retry button');
    check((await fixture('add-block', { date: state.today })).value.id > 0, 'availability changed after the page was cached');

    const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROMIUM_PATH || undefined, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    try {
        const noScript = await browser.newContext({ javaScriptEnabled: false });
        await installProxy(noScript, {});
        const noScriptPage = await noScript.newPage();
        await noScriptPage.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        check((await noScriptPage.locator('#bbe-cal-month').innerText()).trim() === initial.title, 'no-JavaScript visitors retain the server-rendered month');
        check(await noScriptPage.locator('.bbe-calendar [data-date]').count() >= 28 && (await noScriptPage.locator('.bbe-cal-body').innerText()).includes('Enable JavaScript'), 'no-JavaScript fallback explains how to request a booking');
        await noScript.close();

        const hold = { entered: deferred(), release: deferred() };
        const scriptHold = { entered: deferred(), release: deferred() };
        const cachedRun = await newPage(browser, { cachedHtml: cached, cachedPath: state.single_path, holdContext: hold, holdScript: scriptHold, noPrefetch: true });
        const page = cachedRun.page;
        await page.clock.setFixedTime(new Date('2025-06-15T12:00:00Z'));
        const navigation = page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await scriptHold.entered.promise;
        check((await page.locator('#bbe-cal-month').innerText()).includes('Loading') && await page.locator('.bbe-cal-cell[data-date]').count() === 0, 'cached month and dates are not shown even before the script loads');
        scriptHold.release.resolve();
        await navigation;
        await hold.entered.promise;
        check((await page.locator('#bbe-cal-month').innerText()).includes('Loading'), 'stale cached month is replaced with a loading title');
        check(await page.locator('.bbe-cal-cell.is-available').count() === 0, 'stale dates cannot be selected before live availability arrives');
        check(await page.locator('.bbe-cal-nav:disabled').count() === 2 && await page.locator('#bbe-cal-body').getAttribute('aria-busy') === 'true', 'navigation and busy state are accessible during initialization');
        hold.release.resolve();
        await waitMonth(page, state.year, state.month);
        check((await page.locator('#bbe-cal-month').innerText()) === initial.title, 'cached guest page displays the live site month, not the browser clock');
        check(await page.locator('[data-date="' + state.today + '"]').evaluate(node => node.classList.contains('is-blocked')), 'cached availability is replaced by the newly blocked date');
        check((await page.locator('.bbe-calendar th').first().innerText()) === 'Mon', 'configured first weekday is retained');
        check(await page.locator('.bbe-cal-nav:enabled').count() === 2, 'navigation is enabled after initialization');
        for (const [label, viewport] of [
            ['desktop', { width: 1365, height: 900 }], ['tablet', { width: 768, height: 900 }],
            ['mobile', { width: 390, height: 844 }], ['small mobile', { width: 320, height: 700 }],
        ]) await assertSquares(page, viewport, label);
        await page.setViewportSize({ width: 1365, height: 900 });
        await page.locator('.bbe-cal-nav[data-dir="prev"]').click();
        await waitMonth(page, prevY, prevM);
        check((await page.locator('#bbe-cal-month').innerText()) === previous.title, 'previous month loads real content, including the year boundary');
        const countBeforeBack = cachedRun.options.events.filter(event => event.action === 'bbe_get_calendar').length;
        await page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(page, state.year, state.month);
        check(cachedRun.options.events.filter(event => event.action === 'bbe_get_calendar').length === countBeforeBack, 'returning to the live initial month uses the cache instantly');
        const previousRequests = () => cachedRun.options.events.filter(event => event.action === 'bbe_get_calendar' && event.year === prevY && event.month === prevM).length;
        const beforeExpiry = previousRequests();
        await page.clock.setFixedTime(new Date('2025-06-15T12:01:01Z'));
        await page.locator('.bbe-cal-nav[data-dir="prev"]').click();
        await waitMonth(page, prevY, prevM);
        check(previousRequests() === beforeExpiry + 1, 'old month cache is refreshed instead of persisting for the whole session');
        await page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(page, state.year, state.month);
        await page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(page, nextY, nextM);
        const beforeStaleClick = cachedRun.options.events.filter(event => event.action === 'bbe_get_calendar').length;
        await page.clock.setFixedTime(new Date('2025-06-15T12:02:02Z'));
        await page.locator('[data-date="' + state.booking_in + '"]').click();
        await waitMonth(page, nextY, nextM);
        check(await page.locator('#bbe-field-in').inputValue() === '' && cachedRun.options.events.filter(event => event.action === 'bbe_get_calendar').length === beforeStaleClick + 1, 'clicking an expired visible month refreshes it before selecting');
        await page.locator('[data-date="' + state.booking_in + '"]').click();
        check(await page.locator('#bbe-field-in').inputValue() === state.booking_in, 'a date can be selected after its month is refreshed');
        check(cachedRun.options.failures.length === 0, 'cached guest page has no JavaScript or proxy errors: ' + cachedRun.options.failures.join('; '));
        await cachedRun.context.close();

        const legacyRun = await newPage(browser, { cachedHtml: legacy, cachedPath: state.single_path, noPrefetch: true, failContext: 1 });
        await legacyRun.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await legacyRun.page.locator('.bbe-cal-retry').waitFor({ state: 'visible', timeout: 45000 });
        check(await legacyRun.page.locator('.bbe-cal-cell[data-date]').count() === 0, 'old cached markup is made noninteractive when refresh fails');
        await legacyRun.page.locator('.bbe-cal-retry').click();
        await waitMonth(legacyRun.page, state.year, state.month);
        check((await legacyRun.page.locator('#bbe-cal-month').innerText()) === initial.title, 'old cached markup recovers to the current month');
        check(legacyRun.options.failures.length === 0, 'old cached markup has no JavaScript or proxy errors: ' + legacyRun.options.failures.join('; '));
        await legacyRun.context.close();

        const retryRun = await newPage(browser, { noPrefetch: true, failContext: 1 });
        await retryRun.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await retryRun.page.locator('.bbe-cal-retry').waitFor({ state: 'visible', timeout: 45000 });
        check(await retryRun.page.locator('.bbe-cal-cell.is-available').count() === 0, 'initialization failure does not expose stale selectable dates');
        check(await retryRun.page.locator('#bbe-cal-body').getAttribute('aria-busy') === 'false', 'initialization failure clears the busy state');
        await retryRun.page.locator('.bbe-cal-retry').click();
        await waitMonth(retryRun.page, state.year, state.month);
        check(await retryRun.page.locator('.bbe-cal-retry').isHidden(), 'initialization can be retried');
        retryRun.options.failMonth = 1;
        await retryRun.page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await retryRun.page.locator('.bbe-cal-retry').waitFor({ state: 'visible', timeout: 45000 });
        check(await retryRun.page.locator('.bbe-calendar.is-loading').count() === 1, 'month failure keeps noninteractive placeholders');
        check(await retryRun.page.locator('#bbe-cal-body').getAttribute('aria-busy') === 'false', 'month failure clears the busy state');
        await retryRun.page.locator('.bbe-cal-retry').click();
        await waitMonth(retryRun.page, nextY, nextM);
        check(await retryRun.page.locator('[data-date="' + state.blocks.A.start + '"]').evaluate(node => node.classList.contains('is-blocked')), 'retry loads real blocked availability');
        check(retryRun.options.failures.length === 0, 'retry flow has no JavaScript or proxy errors: ' + retryRun.options.failures.join('; '));
        await retryRun.context.close();

        const prefetchRun = await newPage(browser);
        const awaitPrefetch = (year, month) => prefetchRun.page.waitForResponse(response => {
            if (!response.url().endsWith('/wp-admin/admin-ajax.php') || response.request().method() !== 'POST') return false;
            const values = new URLSearchParams(response.request().postData() || '');
            return values.get('action') === 'bbe_get_calendar' && Number(values.get('year')) === year && Number(values.get('month')) === month && response.status() === 200;
        }, { timeout: 45000 });
        const prefetched = Promise.all([awaitPrefetch(prevY, prevM), awaitPrefetch(nextY, nextM)]);
        await prefetchRun.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await waitMonth(prefetchRun.page, state.year, state.month);
        await prefetched;
        const nextRequests = () => prefetchRun.options.events.filter(event => event.action === 'bbe_get_calendar' && event.year === nextY && event.month === nextM).length;
        check(nextRequests() === 1, 'both adjacent months are prefetched in the background');
        await prefetchRun.page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(prefetchRun.page, nextY, nextM);
        check(nextRequests() === 1, 'navigation reuses the prefetched month without another request');
        check(prefetchRun.options.failures.length === 0, 'prefetching has no JavaScript or proxy errors: ' + prefetchRun.options.failures.join('; '));
        await prefetchRun.context.close();

        const december = asJson(await post({ action: 'bbe_get_calendar', nonce: initial.nonce, suite: suiteA, year: state.year, month: 12 })).data;
        const rolloverRun = await newPage(browser, { noPrefetch: true, overrideContext: december });
        await rolloverRun.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await waitMonth(rolloverRun.page, state.year, 12);
        await rolloverRun.page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(rolloverRun.page, state.year + 1, 1);
        check((await rolloverRun.page.locator('#bbe-cal-month').innerText()).includes(String(state.year + 1)), 'December advances to January of the next year');
        await rolloverRun.page.locator('.bbe-cal-nav[data-dir="prev"]').click();
        await waitMonth(rolloverRun.page, state.year, 12);
        check((await rolloverRun.page.locator('#bbe-cal-month').innerText()) === december.title, 'January returns to December of the preceding year');
        check(rolloverRun.options.failures.length === 0, 'year rollover has no JavaScript or proxy errors: ' + rolloverRun.options.failures.join('; '));
        await rolloverRun.context.close();

        const race = { entered: deferred(), release: deferred(), match: info => info.year === nextY && info.month === nextM };
        const raceRun = await newPage(browser, { noPrefetch: true, holdMonth: race });
        await raceRun.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await waitMonth(raceRun.page, state.year, state.month);
        await raceRun.page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await race.entered.promise;
        check(await raceRun.page.locator('#bbe-cal-body').getAttribute('aria-busy') === 'true', 'delayed navigation advertises the loading state');
        const loading = await raceRun.page.locator('.bbe-cal-cell.is-placeholder .bbe-day').first().boundingBox();
        check(loading && Math.abs(loading.width - loading.height) < 0.8, 'loading placeholders are square too');
        const [afterY, afterM] = shift(state.year, state.month, 2);
        await raceRun.page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(raceRun.page, afterY, afterM);
        race.release.resolve();
        await raceRun.page.waitForTimeout(250);
        await waitMonth(raceRun.page, afterY, afterM);
        check((await raceRun.page.locator('#bbe-cal-month').innerText()).includes(String(afterY)), 'late response cannot overwrite the most recent month');
        check(raceRun.options.failures.length === 0, 'rapid navigation has no JavaScript or proxy errors: ' + raceRun.options.failures.join('; '));
        await raceRun.context.close();

        const burstRun = await newPage(browser, { noPrefetch: true });
        await burstRun.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await waitMonth(burstRun.page, state.year, state.month);
        const beforeBurst = burstRun.options.events.filter(event => event.action === 'bbe_get_calendar').length;
        const [burstY, burstM] = shift(state.year, state.month, 8);
        await burstRun.page.evaluate(() => {
            const next = document.querySelector('.bbe-cal-nav[data-dir="next"]');
            for (let i = 0; i < 8; i++) next.click();
        });
        await waitMonth(burstRun.page, burstY, burstM);
        check(burstRun.options.events.filter(event => event.action === 'bbe_get_calendar').length === beforeBurst + 1, 'a rapid burst loads only the final uncached month');
        check(burstRun.options.failures.length === 0, 'burst navigation has no JavaScript or proxy errors: ' + burstRun.options.failures.join('; '));
        await burstRun.context.close();

        const suiteRace = { entered: deferred(), release: deferred(), match: info => info.suite === suiteA };
        const selectorRun = await newPage(browser, { noPrefetch: true, holdMonth: suiteRace });
        await selectorRun.page.goto(origin + state.selector_path, { waitUntil: 'domcontentloaded' });
        await selectorRun.page.locator('#bbe-suite-select:enabled').waitFor({ timeout: 45000 });
        check(await selectorRun.page.locator('.bbe-cal-nav:disabled').count() === 2, 'suite selector begins without navigable stale dates');
        await selectorRun.page.locator('#bbe-suite-select').selectOption(suiteA);
        await suiteRace.entered.promise;
        check((await selectorRun.page.locator('.bbe-calendar.is-loading th').first().innerText()) === 'Mon', 'selector skeleton respects the configured first weekday');
        await selectorRun.page.locator('#bbe-suite-select').selectOption(suiteB);
        await waitMonth(selectorRun.page, state.year, state.month);
        check((await selectorRun.page.locator('[data-bbe-rate]').innerText()).includes('240'), 'new suite rate is shown');
        suiteRace.release.resolve();
        await selectorRun.page.waitForTimeout(250);
        check((await selectorRun.page.locator('[data-bbe-rate]').innerText()).includes('240'), 'late response from the old suite cannot replace the new suite');
        await selectorRun.page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(selectorRun.page, nextY, nextM);
        check(await selectorRun.page.locator('[data-date="' + state.blocks.B.start + '"]').evaluate(node => node.classList.contains('is-blocked')), 'new suite displays its own blocked dates');
        check(await selectorRun.page.locator('[data-date="' + state.blocks.A.start + '"]').evaluate(node => node.classList.contains('is-available')), 'old suite availability does not leak into the new suite');
        check((await selectorRun.page.locator('.bbe-cal-min').innerText()).includes('2 nights'), 'new suite minimum-stay label is refreshed');
        const selectorMonth = monthPrefix(nextY, nextM);
        await selectorRun.page.locator('[data-date="' + selectorMonth + '20"]').click();
        await selectorRun.page.locator('[data-date="' + selectorMonth + '21"]').click();
        check(await selectorRun.page.locator('#bbe-field-out').inputValue() === '' && await selectorRun.page.locator('#bbe-cal-result.bbe-result-warn').isVisible(), 'new suite minimum stay is enforced during selection');
        await selectorRun.page.locator('[data-date="' + selectorMonth + '22"]').click();
        check(await selectorRun.page.locator('#bbe-field-out').inputValue() === selectorMonth + '22', 'a range satisfying the new suite minimum is selectable');
        check(selectorRun.options.failures.length === 0, 'suite switching has no JavaScript or proxy errors: ' + selectorRun.options.failures.join('; '));
        await selectorRun.context.close();

        const longIn = new Date(Date.UTC(nextY, nextM, 0)).toISOString().slice(0, 10);
        const [longOutY, longOutM] = shift(state.year, state.month, 3);
        const longOut = monthPrefix(longOutY, longOutM) + '01';
        async function startUnknownRange(run) {
            await run.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
            await waitMonth(run.page, state.year, state.month);
            await run.page.locator('.bbe-cal-nav[data-dir="next"]').click();
            await waitMonth(run.page, nextY, nextM);
            await run.page.locator('[data-date="' + longIn + '"]').click();
            await run.page.evaluate(() => {
                const next = document.querySelector('.bbe-cal-nav[data-dir="next"]');
                next.click(); next.click();
            });
            await waitMonth(run.page, longOutY, longOutM);
        }
        const availabilityHold = { entered: deferred(), release: deferred() };
        const selectionRace = await newPage(browser, { noPrefetch: true, holdAvailability: availabilityHold });
        await startUnknownRange(selectionRace);
        await selectionRace.page.locator('[data-date="' + longOut + '"]').click();
        await availabilityHold.entered.promise;
        await selectionRace.page.locator('#bbe-clear-dates').click();
        availabilityHold.release.resolve();
        await selectionRace.page.waitForTimeout(250);
        check(await selectionRace.page.locator('#bbe-field-in').inputValue() === '' && await selectionRace.page.locator('#bbe-field-out').inputValue() === '', 'late cross-month validation cannot restore cleared dates');
        check(selectionRace.options.failures.length === 0, 'cross-month race has no JavaScript or proxy errors: ' + selectionRace.options.failures.join('; '));
        await selectionRace.context.close();

        const availabilityFailure = await newPage(browser, { noPrefetch: true, failAvailability: 1 });
        await startUnknownRange(availabilityFailure);
        await availabilityFailure.page.locator('[data-date="' + longOut + '"]').click();
        await availabilityFailure.page.locator('#bbe-cal-result.bbe-result-error').waitFor({ state: 'visible', timeout: 45000 });
        check(await availabilityFailure.page.locator('#bbe-field-out').inputValue() === '', 'failed cross-month validation does not assume the range is available');
        await availabilityFailure.page.locator('[data-date="' + longOut + '"]').click();
        await availabilityFailure.page.waitForFunction(date => document.querySelector('#bbe-field-out').value === date, longOut, { timeout: 45000 });
        check(await availabilityFailure.page.locator('#bbe-field-in').inputValue() === longIn, 'retrying cross-month validation keeps the correct check-in');
        check(availabilityFailure.options.failures.length === 0, 'cross-month retry has no JavaScript or proxy errors: ' + availabilityFailure.options.failures.join('; '));
        await availabilityFailure.context.close();

        const login = await fixture('login');
        const loginCookies = (login.headers['set-cookie'] || []).map(cookieObject);
        check(loginCookies.length > 0, 'test administrator session can be created');
        const authCookie = (login.headers['set-cookie'] || []).map(raw => raw.split(';')[0]).concat(fixtureHeaders.cookie).join('; ');
        const authContext = asJson(await post({ action: 'bbe_calendar_context', suite: suiteA }, authCookie)).data;
        check(authContext.nonce !== initial.nonce, 'logged-in context issues a nonce for that session');
        check((await post({ action: 'bbe_get_calendar', nonce: authContext.nonce, suite: suiteA, year: nextY, month: nextM }, authCookie)).status === 200, 'logged-in navigation accepts its own fresh nonce');
        check((await post({ action: 'bbe_get_calendar', nonce: authContext.nonce, suite: suiteA, year: nextY, month: nextM })).status === 403, 'logged-in nonce is not accepted for a guest');
        const authRun = await newPage(browser, { noPrefetch: true });
        await authRun.context.addCookies(loginCookies);
        await authRun.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await waitMonth(authRun.page, state.year, state.month);
        await authRun.page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(authRun.page, nextY, nextM);
        check(await authRun.page.locator('[data-date="' + state.blocks.A.start + '"]').evaluate(node => node.classList.contains('is-blocked')), 'logged-in calendar navigates with the same accurate content');
        check(authRun.options.failures.length === 0, 'logged-in flow has no JavaScript or proxy errors: ' + authRun.options.failures.join('; '));
        await authRun.context.close();

        const bookingRun = await newPage(browser, { noPrefetch: true, expireMonth: 1 });
        await bookingRun.page.goto(origin + state.single_path, { waitUntil: 'domcontentloaded' });
        await waitMonth(bookingRun.page, state.year, state.month);
        await bookingRun.page.locator('.bbe-cal-nav[data-dir="next"]').click();
        await waitMonth(bookingRun.page, nextY, nextM);
        check(bookingRun.options.events.some(event => event.action === 'bbe_get_calendar' && event.corrupted && event.status === 403), 'expired month nonce receives a real WordPress rejection');
        check(bookingRun.options.events.filter(event => event.action === 'bbe_calendar_context').length >= 2, 'expired nonce is refreshed without reloading the page');
        check(bookingRun.options.events.some(event => event.action === 'bbe_get_calendar' && !event.corrupted && event.status === 200), 'month request is retried once with the refreshed nonce');
        const blockedMonth = monthPrefix(nextY, nextM);
        await bookingRun.page.locator('[data-date="' + blockedMonth + '09"]').click();
        await bookingRun.page.locator('[data-date="' + blockedMonth + '14"]').click();
        check(await bookingRun.page.locator('#bbe-field-in').inputValue() === blockedMonth + '14' && await bookingRun.page.locator('#bbe-field-out').inputValue() === '', 'a selection cannot cross a blocked night');
        check(await bookingRun.page.locator('#bbe-cal-result.bbe-result-warn').isVisible(), 'crossing a blocked night explains the changed selection');
        await bookingRun.page.locator('#bbe-clear-dates').click();
        const checkIn = bookingRun.page.locator('[data-date="' + state.booking_in + '"]');
        const checkOut = bookingRun.page.locator('[data-date="' + state.booking_out + '"]');
        check(await checkIn.getAttribute('tabindex') === '0' && await checkOut.getAttribute('tabindex') === '0', 'available dates remain keyboard accessible');
        await checkIn.focus();
        await checkIn.press('Enter');
        await checkOut.focus();
        await checkOut.press('Space');
        check(await bookingRun.page.locator('#bbe-field-in').inputValue() === state.booking_in && await bookingRun.page.locator('#bbe-field-out').inputValue() === state.booking_out, 'keyboard selects a valid date range');
        await bookingRun.page.locator('input[name="guest_name"]').fill('Calendar Fixture');
        await bookingRun.page.locator('input[name="guest_email"]').fill('calendar-fixture@example.test');
        await bookingRun.page.locator('input[name="guest_phone"]').fill('555-0100');
        const before = (await fixture('booking-count')).value.count;
        bookingRun.options.expireSubmit = 1;
        await bookingRun.page.locator('#bbe-submit').click();
        await bookingRun.page.locator('#bbe-result').filter({ hasText: /request/i }).waitFor({ timeout: 45000 });
        await waitMonth(bookingRun.page, nextY, nextM);
        const after = (await fixture('booking-count')).value.count;
        const submitted = bookingRun.options.events.filter(event => event.action === 'bbe_submit_booking');
        check(submitted.length === 2 && submitted[0].status === 403 && submitted[1].status === 200, 'only an explicitly rejected booking submission is retried');
        check(after === before + 1, 'nonce retry creates exactly one booking');
        check(await bookingRun.page.locator('[data-date="' + state.booking_in + '"]').evaluate(node => node.classList.contains('is-booked')), 'calendar refreshes the newly booked night');
        const duplicate = asJson(await post({ action: 'bbe_check_availability', nonce: initial.nonce, suite: suiteA, check_in: state.booking_in, check_out: state.booking_out }));
        check(duplicate.success === false, 'server availability validation rejects the booked range');

        const month = monthPrefix(nextY, nextM);
        await bookingRun.page.locator('[data-date="' + month + '04"]').click();
        await bookingRun.page.locator('[data-date="' + month + '05"]').click();
        bookingRun.options.dropSubmitResponse = 1;
        const priorSubmits = bookingRun.options.events.filter(event => event.action === 'bbe_submit_booking').length;
        await bookingRun.page.locator('#bbe-submit').click();
        await bookingRun.page.locator('#bbe-result.bbe-result-error').waitFor({ state: 'visible', timeout: 45000 });
        await bookingRun.page.waitForTimeout(250);
        const afterDropped = (await fixture('booking-count')).value.count;
        check(bookingRun.options.events.filter(event => event.action === 'bbe_submit_booking').length === priorSubmits + 1, 'ambiguous failed response is never automatically retried');
        check(afterDropped === after + 1, 'lost-response fixture was processed once by the server');
        check(bookingRun.options.failures.length === 0, 'booking flow has no JavaScript or proxy errors: ' + bookingRun.options.failures.join('; '));
        await bookingRun.context.close();
        console.log('Public calendar browser: ' + checks + ' assertions passed.');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error('FAIL:', error.stack || error.message);
    process.exit(1);
});
