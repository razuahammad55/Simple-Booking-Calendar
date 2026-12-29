/** Render captured email HTML at desktop/mobile sizes. No emails are sent. */
'use strict';
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright-core');

const dir = process.env.BBE_EMAIL_FIXTURE_DIR;
const chromePath = process.env.CHROMIUM_PATH;
if (!dir || !chromePath) {
    throw new Error('Set BBE_EMAIL_FIXTURE_DIR and CHROMIUM_PATH. Use a disposable fixture site.');
}
const screenshotDir = process.env.BBE_EMAIL_SCREENSHOTS_DIR;
if (screenshotDir) fs.mkdirSync(screenshotDir, { recursive: true });
let checks = 0;
function check(value, message) {
    checks++;
    if (!value) throw new Error(`Assertion ${checks}: ${message}`);
}
async function measure(page) {
    return page.evaluate(() => {
        const shell = document.querySelector('.bbe-shell').getBoundingClientRect();
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        const outliers = [];
        while (walker.nextNode()) {
            const node = walker.currentNode;
            if (!node.textContent.trim()) continue;
            const range = document.createRange();
            range.selectNodeContents(node);
            const rect = range.getBoundingClientRect();
            if (rect.width && (rect.left < shell.left - 1 || rect.right > shell.right + 1)) {
                outliers.push({ text: node.textContent.trim().slice(0, 40), left: rect.left, right: rect.right });
            }
        }
        return { shell: { left: shell.left, right: shell.right, width: shell.width }, viewport: window.innerWidth, scroll: document.documentElement.scrollWidth, outliers };
    });
}

(async () => {
    const browser = await chromium.launch({
        executablePath: chromePath,
        headless: true,
        args: process.env.BBE_CHROMIUM_ARGS ? JSON.parse(process.env.BBE_CHROMIUM_ARGS) : ['--no-sandbox', '--disable-dev-shm-usage'],
    });
    try {
        const context = await browser.newContext({ viewport: { width: 1200, height: 900 }, deviceScaleFactor: 1 });
        const iconDir = path.resolve(__dirname, '../../Milestone-2/public/images/email');
        let blockImages = false;
        await context.route('**/*', async route => {
            const url = new URL(route.request().url());
            const filename = path.basename(url.pathname);
            if (!blockImages && /\/public\/images\/email\/[a-z-]+\.png$/.test(url.pathname) && fs.existsSync(path.join(iconDir, filename))) {
                await route.fulfill({ status: 200, contentType: 'image/png', body: fs.readFileSync(path.join(iconDir, filename)) });
            } else {
                await route.abort();
            }
        });
        const page = await context.newPage();
        const cases = [
            ['admin', 'Action Required', 'Review in WordPress', ['bell-white', 'person-blue', 'people-blue', 'mail-blue', 'phone-blue', 'note-blue', 'arrow-white']],
            ['pending', 'Pending Owner Approval', 'How payment & approval work', ['house-white', 'clock-blue', 'shield-blue']],
            ['approved', 'Booking Approved', 'Your stay is confirmed', ['house-white', 'check-green']],
            ['declined', 'Booking Declined', 'Browse Available Suites', ['house-white', 'x-red', 'calendar-blue', 'arrow-white']],
            ['cancelled', 'Reservation Cancelled', 'cancelled', ['house-white', 'x-red']],
            ['long-admin', 'Action Required', 'Review in WordPress', ['bell-white', 'person-blue', 'note-blue']],
        ];
        for (const [name, badge, expected, expectedIcons] of cases) {
            const captured = fs.readFileSync(path.join(dir, `${name}.html`), 'utf8');
            // Browsers cannot resolve email-only cid: URLs. Map each to a
            // locally intercepted fixture URL; the PHP test separately checks
            // that the actual MIME parts contain these exact PNG bytes.
            const html = captured.replace(/src="cid:bbe-email-([a-z-]+)@bluebird-booking"/g,
                (_match, icon) => `src="https://fixture.invalid/public/images/email/${icon}.png"`);
            check(html !== captured, `${name}: captured email references embedded icons`);
            for (const width of [1200, 375, 320]) {
                await page.setViewportSize({ width, height: 900 });
                await page.setContent(html, { waitUntil: 'load' });
                check(await page.getByText(badge, { exact: false }).count() > 0, `${name} ${width}: status text present`);
                check(await page.getByText(expected, { exact: false }).count() > 0, `${name} ${width}: main content present`);
                check(await page.locator('h1').isVisible(), `${name} ${width}: heading visible`);
                const icons = await page.locator('img.bbe-email-icon').evaluateAll(images => images.map(image => ({ name: image.dataset.icon, loaded: image.complete && image.naturalWidth === 96 })));
                check(icons.length > 0 && icons.every(icon => icon.loaded), `${name} ${width}: all bundled icons load: ${JSON.stringify(icons)}`);
                check(expectedIcons.every(expectedIcon => icons.some(icon => icon.name === expectedIcon)), `${name} ${width}: mockup icons are present`);
                const dims = await measure(page);
                check(dims.shell.width <= Math.min(800, width) + 1, `${name} ${width}: shell fits viewport: ${JSON.stringify(dims)}`);
                if (width === 1200) check(Math.abs(dims.shell.width - 800) <= 1, `${name}: desktop shell uses the requested 800px`);
                check(dims.scroll <= width + 1, `${name} ${width}: no horizontal document overflow: ${JSON.stringify(dims)}`);
                check(dims.outliers.length === 0, `${name} ${width}: no text outside shell: ${JSON.stringify(dims.outliers)}`);
                if (width <= 520) {
                    const ref = await page.locator('.bbe-header-reference span').boundingBox();
                    check(ref && ref.height < 38, `${name} ${width}: booking reference stays on one readable line`);
                }
                if (name === 'pending') {
                    const totalLines = await page.locator('.bbe-summary-total').evaluate(element => {
                        const range = document.createRange();
                        range.selectNodeContents(element);
                        return range.getClientRects().length;
                    });
                    check(totalLines === 1, `pending ${width}: estimated price remains on one line`);
                }
                if (name === 'admin') {
                    const review = await page.getByRole('link', { name: /Review in WordPress/ }).boundingBox();
                    const email = await page.getByRole('link', { name: /Email Clara/ }).boundingBox();
                    check(review && email, `admin ${width}: both actions visible`);
                    check(width <= 520 ? email.y > review.y + 20 : Math.abs(email.y - review.y) < 3, `admin ${width}: actions stack only on small screens`);
                    const dates = await page.locator('.bbe-admin-dates td').evaluateAll(cells => cells.map(cell => ({ y: cell.getBoundingClientRect().y, width: cell.getBoundingClientRect().width })));
                    check(dates.length === 3 && (width <= 360
                        ? dates[0].y < dates[1].y && dates[1].y < dates[2].y && dates.every(cell => cell.width > 200)
                        : Math.abs(dates[0].y - dates[2].y) < 2), `admin ${width}: date strip remains readable`);
                }
                if (name === 'declined') {
                    const link = page.getByRole('link', { name: /Browse Available Suites/ });
                    check(await link.isVisible() && /^https?:/.test(await link.getAttribute('href')), `decline ${width}: browse action is visible and linked`);
                }
                if (screenshotDir && (width === 1200 || width === 375 || (width === 320 && name === 'admin')) && name !== 'long-admin') {
                    await page.screenshot({ path: path.join(screenshotDir, `${name}-${width}.png`), fullPage: true });
                }
            }
            // Simulate clients that strip head styles and do not show images.
            // Text and actions must remain understandable even without icons.
            await page.setViewportSize({ width: 320, height: 900 });
            blockImages = true;
            const blockedHtml = html
                .replace(/<style\b[^>]*>[\s\S]*?<\/style>/gi, '')
                .replace(/https:\/\/fixture\.invalid\/public\/images\/email\//g, 'https://fixture.invalid/blocked/');
            await page.setContent(blockedHtml, { waitUntil: 'load' });
            const fallback = await measure(page);
            check(await page.locator('img.bbe-email-icon').evaluateAll(images => images.length > 0 && images.every(image => image.complete && image.naturalWidth === 0)), `${name}: blocked-image fallback actually blocks the icons`);
            check(fallback.scroll <= 321 && fallback.shell.width <= 321, `${name}: inline-only fallback fits: ${JSON.stringify(fallback)}`);
            check(fallback.outliers.length === 0, `${name}: inline-only text stays inside the shell: ${JSON.stringify(fallback.outliers)}`);
            check(await page.locator('h1').isVisible() && await page.getByText(badge, { exact: false }).count() > 0 && await page.getByText(expected, { exact: false }).count() > 0, `${name}: content remains visible with icons blocked`);
            if (name === 'admin' || name === 'declined') {
                const action = page.getByRole('link', { name: name === 'admin' ? /Review in WordPress/ : /Browse Available Suites/ });
                check(await action.isVisible() && /^https?:/.test(await action.getAttribute('href')), `${name}: action remains usable with icons blocked`);
            }
            blockImages = false;
        }
        console.log(`Email browser layout: ${checks} assertions passed.`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error.stack || error); process.exitCode = 1; });
