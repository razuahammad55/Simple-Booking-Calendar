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
        const page = await context.newPage();
        const cases = [
            ['admin', 'Action Required', 'Review in WordPress'],
            ['pending', 'Pending Owner Approval', 'How payment & approval work'],
            ['approved', 'Booking Approved', 'Your stay is confirmed'],
            ['declined', 'Booking Declined', 'Browse Available Suites'],
            ['cancelled', 'Reservation Cancelled', 'cancelled'],
            ['long-admin', 'Action Required', 'Review in WordPress'],
        ];
        for (const [name, badge, expected] of cases) {
            const html = fs.readFileSync(path.join(dir, `${name}.html`), 'utf8');
            for (const width of [1200, 375, 320]) {
                await page.setViewportSize({ width, height: 900 });
                await page.setContent(html, { waitUntil: 'load' });
                check(await page.getByText(badge, { exact: false }).count() > 0, `${name} ${width}: status text present`);
                check(await page.getByText(expected, { exact: false }).count() > 0, `${name} ${width}: main content present`);
                check(await page.locator('h1').isVisible(), `${name} ${width}: heading visible`);
                const dims = await measure(page);
                check(dims.shell.width <= Math.min(620, width) + 1, `${name} ${width}: shell fits viewport: ${JSON.stringify(dims)}`);
                check(dims.scroll <= width + 1, `${name} ${width}: no horizontal document overflow: ${JSON.stringify(dims)}`);
                check(dims.outliers.length === 0, `${name} ${width}: no text outside shell: ${JSON.stringify(dims.outliers)}`);
                if (width <= 520) {
                    const ref = await page.locator('.bbe-header-reference span').boundingBox();
                    check(ref && ref.height < 38, `${name} ${width}: booking reference stays on one readable line`);
                }
                if (name === 'admin') {
                    const review = await page.getByRole('link', { name: /Review in WordPress/ }).boundingBox();
                    const email = await page.getByRole('link', { name: /Email guest/ }).boundingBox();
                    check(review && email, `admin ${width}: both actions visible`);
                    check(width <= 520 ? email.y > review.y + 20 : Math.abs(email.y - review.y) < 3, `admin ${width}: actions stack only on small screens`);
                }
                if (name === 'declined') {
                    const link = page.getByRole('link', { name: /Browse Available Suites/ });
                    check(await link.isVisible() && /^https?:/.test(await link.getAttribute('href')), `decline ${width}: browse action is visible and linked`);
                }
                if (screenshotDir && (width === 1200 || width === 375) && name !== 'long-admin') {
                    await page.screenshot({ path: path.join(screenshotDir, `${name}-${width}.png`), fullPage: true });
                }
            }
            // Many mail clients strip head styles. The inline-table fallback
            // must still fit without the responsive media query.
            await page.setViewportSize({ width: 320, height: 900 });
            await page.setContent(html.replace(/<style\b[^>]*>[\s\S]*?<\/style>/gi, ''), { waitUntil: 'load' });
            const fallback = await measure(page);
            check(fallback.scroll <= 321 && fallback.shell.width <= 321, `${name}: inline-only fallback fits: ${JSON.stringify(fallback)}`);
            check(fallback.outliers.length === 0, `${name}: inline-only text stays inside the shell: ${JSON.stringify(fallback.outliers)}`);
            check(await page.locator('h1').isVisible(), `${name}: inline-only heading visible`);
        }
        console.log(`Email browser layout: ${checks} assertions passed.`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error.stack || error); process.exitCode = 1; });
