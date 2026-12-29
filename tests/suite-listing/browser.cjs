/*
 * Browser coverage for a disposable WordPress site seeded by
 * wordpress-integration.php. Requires Playwright and Chromium.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const host = process.env.WP_TEST_HOST;
const target = process.env.WP_PROXY_TARGET || 'http://127.0.0.1:9400';
const statePath = process.env.BBE_LISTING_FIXTURE_STATE;
const chromiumPath = process.env.CHROMIUM_PATH;
if (!host || !statePath || !chromiumPath) {
    throw new Error('Set WP_TEST_HOST, BBE_LISTING_FIXTURE_STATE and CHROMIUM_PATH.');
}
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
let checks = 0;
function check(condition, message) {
    checks++;
    if (!condition) throw new Error(`Assertion ${checks}: ${message}`);
}
async function columns(page) {
    return page.locator('.bbe-suite-grid').evaluate(el => getComputedStyle(el).gridTemplateColumns.split(' ').filter(Boolean).length);
}
async function firstTitle(page) {
    return (await page.locator('.bbe-suite-card .bbe-suite-title').first().innerText()).trim();
}

(async () => {
    const browser = await chromium.launch({ executablePath: chromiumPath, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    // The browser sees the real preview origin, while all traffic stays local.
    await context.route(`https://${host}/**`, async route => {
        const request = route.request();
        const url = new URL(request.url());
        const headers = { ...request.headers(), host, 'x-forwarded-proto': 'https' };
        const response = await route.fetch({ url: `${target}${url.pathname}${url.search}`, headers, maxRedirects: 0 });
        await route.fulfill({ response });
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    try {
        let response = await page.goto(state.archive, { waitUntil: 'networkidle' });
        check(response.status() === 200, 'suite archive loads');
        check(await page.locator('.bbe-suite-card').count() === 9, 'archive contains nine cards');
        check(await columns(page) === 3, 'desktop archive is three columns');
        const rows = await page.locator('.bbe-suite-card').evaluateAll(els => new Set(els.map(el => Math.round(el.getBoundingClientRect().top))).size);
        check(rows === 3, 'nine desktop cards form three rows');
        check(await page.locator('#bbe-suites-css').count() === 1, 'listing stylesheet is loaded');
        check(await firstTitle(page) === 'Listing Fixture Suite 19', 'newest suite appears first');
        check(await page.locator('header.wp-block-template-part, header.bbe-fixture-header-wrapper, #masthead').count() >= 1, 'theme header is present');
        check(await page.locator('footer.wp-block-template-part, #colophon').count() >= 1, 'theme footer is present');
        if (state.custom_block_parts && await page.locator('.wp-site-blocks').count()) {
            check(await page.locator('header.bbe-fixture-header-wrapper .bbe-fixture-header').count() === 1, 'archive preserves the selected block header and its wrapper');
            check(await page.locator('footer.bbe-fixture-footer').count() === 1, 'archive uses the customized block footer selected by the theme');
            check(await page.locator('meta[name="viewport"]').count() === 1, 'block archive emits one viewport meta tag');
        }
        check(await page.locator('.bbe-suite-card').first().locator('.bbe-suite-minimum').innerText() === '3-night min', 'minimum-stay badge is visible');
        check((await page.locator('.bbe-suite-card').first().locator('.bbe-suite-price').innerText()).includes('$300.50'), 'rate is visible');
        check((await page.locator('.bbe-suite-card').first().locator('.bbe-suite-photos').innerText()).includes('3 photos'), 'gallery photo count is visible');
        check(await page.locator('.bbe-suite-card').first().locator('.bbe-suite-photo-previews img').count() === 2, 'two gallery thumbnails are shown');
        check(await page.locator('.bbe-suite-photo-previews img').first().evaluate(img => Math.abs(img.getBoundingClientRect().width - 25) < 1 && Math.abs(img.getBoundingClientRect().height - 25) < 1), 'gallery thumbnails stay small despite theme image styles');
        check(await page.locator('.bbe-suite-featured').first().evaluate(img => img.complete && img.naturalWidth > 0), 'featured image loads');
        check(await page.locator('.bbe-suite-featured').first().evaluate(img => Math.abs(img.getBoundingClientRect().height - img.closest('.bbe-suite-media').getBoundingClientRect().height) < 1), 'featured image fills the card despite theme image styles');
        check(await page.locator('.bbe-suite-card').first().locator('dl > div').count() === 4, 'all four suite metrics are present');
        check(await page.locator('.bbe-suite-card').first().locator('dd').nth(2).evaluate(el => el.scrollHeight <= parseFloat(getComputedStyle(el).lineHeight) + 1 && parseFloat(getComputedStyle(el).paddingLeft) === 0), 'theme styles do not wrap the square-footage value');
        check((await page.locator('.bbe-suite-card').first().locator('.bbe-suite-explore').getAttribute('href')) === state.featured_suite, 'Explore Suite has the correct destination');
        check((await page.locator('.bbe-suites-pagination [aria-current="page"]').innerText()).trim() === '1', 'current page is accessible');
        if (process.env.BBE_SCREENSHOT_PATH) await page.screenshot({ path: process.env.BBE_SCREENSHOT_PATH, fullPage: true });

        await page.locator('.bbe-suites-pagination a.next').click();
        await page.waitForLoadState('networkidle');
        check(await firstTitle(page) === 'Listing Fixture Suite 10', 'archive next page shows older suites');
        check(await page.locator('.bbe-suite-card').count() === 9, 'archive page two contains nine cards');
        await page.locator('.bbe-suites-pagination a.next').click();
        await page.waitForLoadState('networkidle');
        check(await firstTitle(page) === 'Listing Fixture Suite 01' && await page.locator('.bbe-suite-card').count() === 1, 'archive last page shows the remaining suite');
        await page.locator('.bbe-suites-pagination a.prev').click();
        await page.waitForLoadState('networkidle');
        check(await firstTitle(page) === 'Listing Fixture Suite 10', 'archive previous link works');
        await page.locator('.bbe-suites-pagination a.prev').click();
        await page.waitForLoadState('networkidle');
        check(await firstTitle(page) === 'Listing Fixture Suite 19', 'archive previous link returns to page one');

        await page.setViewportSize({ width: 900, height: 1000 });
        check(await columns(page) === 2, 'tablet archive uses two columns');
        await page.setViewportSize({ width: 390, height: 844 });
        check(await columns(page) === 1, 'mobile archive uses one column');
        check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'mobile archive does not overflow horizontally');
        await page.setViewportSize({ width: 1440, height: 1000 });
        await page.locator('.bbe-suites').evaluate(el => { el.style.width = '500px'; });
        check(await columns(page) === 1, 'grid responds to a narrow page-builder column on a wide screen');

        const roomsSeparator = state.rooms.includes('?') ? '&' : '?';
        await page.goto(`${state.rooms}${roomsSeparator}campaign=summer`, { waitUntil: 'networkidle' });
        check(await page.locator('.bbe-suite-card').count() === 9 && await firstTitle(page) === 'Listing Fixture Suite 19', 'Rooms shortcode renders the same first nine cards');
        check((await page.locator('body').innerText()).includes('Before') && (await page.locator('body').innerText()).includes('After'), 'shortcode preserves surrounding page content');
        await page.locator('.bbe-suites-pagination a.next').click();
        await page.waitForLoadState('networkidle');
        check(await firstTitle(page) === 'Listing Fixture Suite 10', 'shortcode next link shows older suites');
        check(page.url().includes('bbe_suites_page=2') && page.url().includes('campaign=summer'), 'shortcode pagination preserves the host page query');
        await page.locator('.bbe-suites-pagination a.next').click();
        await page.waitForLoadState('networkidle');
        check(await page.locator('.bbe-suite-card').count() === 1 && await firstTitle(page) === 'Listing Fixture Suite 01', 'shortcode last page works');
        await page.locator('.bbe-suites-pagination a.prev').click();
        await page.waitForLoadState('networkidle');
        check(await firstTitle(page) === 'Listing Fixture Suite 10', 'shortcode previous link works');

        await page.goto(state.limited, { waitUntil: 'networkidle' });
        check(await page.locator('.bbe-suite-card').count() === 3 && await firstTitle(page) === 'Listing Fixture Suite 19', 'limited shortcode shows only three newest suites');
        check((await page.locator('.bbe-suite-card .bbe-suite-title').last().innerText()).includes('Suite 17'), 'limited shortcode stops after the third newest suite');
        check(await page.locator('.bbe-suites-pagination').count() === 0, 'limited shortcode has no pagination');
        check(await page.locator('#bbe-suites-css').count() === 1, 'limited shortcode loads its stylesheet');
        // Simulate the full-width page-builder row needed for three columns.
        await page.locator('.bbe-suites').evaluate(el => { el.style.width = '1200px'; el.style.maxWidth = 'none'; });
        check(await columns(page) === 3, 'limited grid has three columns when desktop space permits');
        const limitedRows = await page.locator('.bbe-suite-card').evaluateAll(els => new Set(els.map(el => Math.round(el.getBoundingClientRect().top))).size);
        check(limitedRows === 1, 'the three limited suites occupy one desktop row');
        await page.setViewportSize({ width: 390, height: 844 });
        await page.locator('.bbe-suites').evaluate(el => { el.style.width = ''; el.style.maxWidth = ''; });
        check(await columns(page) === 1, 'limited shortcode automatically uses one mobile column');
        check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'limited shortcode does not overflow on mobile');
        const limitedSeparator = state.limited.includes('?') ? '&' : '?';
        await page.goto(`${state.limited}${limitedSeparator}bbe_suites_page=2`, { waitUntil: 'networkidle' });
        check(await page.locator('.bbe-suite-card').count() === 3 && await firstTitle(page) === 'Listing Fixture Suite 19' && await page.locator('.bbe-suites-pagination').count() === 0, 'a page query cannot change the limited selection');
        await page.setViewportSize({ width: 1440, height: 1000 });

        await page.goto(state.dynamic, { waitUntil: 'networkidle' });
        check(await page.locator('.bbe-suite-card').count() === 9, 'page-builder-injected shortcode renders');
        check(await page.locator('#bbe-suites-css').count() === 1, 'dynamically rendered shortcode loads its stylesheet');
        check(await page.locator('.bbe-suite-grid').evaluate(el => getComputedStyle(el).display) === 'grid', 'dynamic shortcode is styled');

        await page.goto(state.archive, { waitUntil: 'networkidle' });
        await page.locator('.bbe-suite-card').first().locator('.bbe-suite-explore').click();
        await page.waitForLoadState('networkidle');
        check(page.url() === state.featured_suite, 'Explore Suite opens the individual suite');
        check(await page.locator('.bbe-booking').count() >= 1, 'existing suite booking shortcode still appears');
        await page.goto(state.auto_suite, { waitUntil: 'networkidle' });
        check(await page.locator('.bbe-booking').count() === 1, 'automatic suite booking calendar still appears');

        const feed = new URL(state.archive);
        if (feed.searchParams.has('post_type')) {
            feed.searchParams.set('feed', 'rss2');
        } else {
            feed.pathname = feed.pathname.replace(/\/?$/, '/feed/');
        }
        response = await page.goto(feed.toString(), { waitUntil: 'networkidle' });
        const rss = await response.text();
        check(response.status() === 200 && /<rss(?:\s|>)/.test(rss), 'suite RSS feed still renders as XML');
        check((rss.match(/<item>/g) || []).length === 7, 'suite RSS feed keeps its own configured item limit');

        const search = new URL('/', state.archive);
        search.searchParams.set('post_type', 'bbe_suite');
        search.searchParams.set('s', 'Listing Fixture Suite 19');
        response = await page.goto(search.toString(), { waitUntil: 'networkidle' });
        check(response.status() === 200 && await page.locator('.bbe-suites-archive').count() === 0, 'suite search keeps the theme search template');
        check(await page.locator(`a[href="${state.featured_suite}"]`).count() >= 1, 'suite search still finds a matching suite');
        check(errors.length === 0, `no browser errors: ${errors.join('; ')}`);
        console.log(`Suite listing browser: ${checks} assertions passed.`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error.stack || error); process.exit(1); });
