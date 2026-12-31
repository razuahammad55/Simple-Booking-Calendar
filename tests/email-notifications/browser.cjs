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
                const background = await page.evaluate(() => ({
                    body: getComputedStyle(document.body).backgroundColor,
                    outer: getComputedStyle(document.body.querySelector(':scope > table')).backgroundColor,
                    fallback: document.body.querySelector(':scope > table').getAttribute('bgcolor'),
                }));
                check(background.body === 'rgb(207, 204, 217)' && background.outer === 'rgb(207, 204, 217)' && background.fallback.toLowerCase() === '#cfccd9', `${name} ${width}: requested outer background is applied: ${JSON.stringify(background)}`);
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
                if (['pending', 'approved', 'declined', 'cancelled'].includes(name)) {
                    const footer = page.locator('.bbe-footer-label');
                    check(await footer.isVisible() && await footer.innerText() === 'Questions? Reply directly to this email', `${name} ${width}: guest footer uses the requested wording`);
                    const footerStyle = await footer.evaluate(element => ({ size: parseFloat(getComputedStyle(element).fontSize), weight: parseInt(getComputedStyle(element).fontWeight, 10) }));
                    check(footerStyle.size === 16 && footerStyle.weight >= 700, `${name} ${width}: guest footer is slightly smaller but still emphasized`);
                }
                if (['pending', 'approved', 'declined'].includes(name)) {
                    const type = await page.evaluate(() => ({
                        heading: parseFloat(getComputedStyle(document.querySelector('h1')).fontSize),
                        intro: parseFloat(getComputedStyle(document.querySelector('h1 + p')).fontSize),
                        suite: parseFloat(getComputedStyle(document.querySelector('.bbe-stay-card-heading td')).fontSize),
                        date: parseFloat(getComputedStyle(document.querySelector('.bbe-stay-card-date strong')).fontSize),
                    }));
                    check(type.heading === (width <= 520 ? 23 : 26) && type.intro === 15 && type.suite === 16 && type.date === 16, `${name} ${width}: typography matches the request email: ${JSON.stringify(type)}`);
                }
                if (name === 'pending') {
                    const totalLines = await page.locator('.bbe-summary-total').evaluate(element => {
                        const range = document.createRange();
                        range.selectNodeContents(element);
                        return range.getClientRects().length;
                    });
                    check(totalLines === 1, `pending ${width}: estimated price remains on one line`);
                    const steps = await page.locator('.bbe-steps-card').innerText();
                    check(steps.includes('Owner reaches out:') && steps.includes('Pay via CashApp or Venmo:') && steps.includes('Dates secured:') && (steps.match(/24 hours/g) || []).length === 2, `pending ${width}: all updated manual-payment steps are visible`);
                }
                if (name === 'admin') {
                    check(await page.getByText('Special Requests/Questions:', { exact: true }).isVisible(), `admin ${width}: special requests use the new label`);
                    const review = await page.getByRole('link', { name: /Review in WordPress/ }).boundingBox();
                    const email = await page.getByRole('link', { name: /Email Clara/ }).boundingBox();
                    check(review && email, `admin ${width}: both actions visible`);
                    check(width <= 520 ? email.y > review.y + 20 : Math.abs(email.y - review.y) < 3, `admin ${width}: actions stack only on small screens`);
                    const dates = await page.locator('.bbe-admin-dates td').evaluateAll(cells => cells.map(cell => ({ y: cell.getBoundingClientRect().y, width: cell.getBoundingClientRect().width })));
                    check(dates.length === 3 && (width <= 360
                        ? dates[0].y < dates[1].y && dates[1].y < dates[2].y && dates.every(cell => cell.width > 200)
                        : Math.abs(dates[0].y - dates[2].y) < 2), `admin ${width}: date strip remains readable`);
                }
                if (name === 'approved') {
                    const rate = page.locator('.bbe-approved-rate');
                    const paid = page.locator('.bbe-paid-badge');
                    const total = page.locator('.bbe-approved-total');
                    check(await rate.isVisible() && await rate.innerText() === '$300 × 3 nights', `approved ${width}: the nightly rate and booked nights are visible`);
                    check(await paid.isVisible() && await paid.innerText() === 'Paid in full', `approved ${width}: the paid-in-full badge is visible`);
                    check(await total.isVisible() && await total.innerText() === '$900.00', `approved ${width}: the calculated total is visible`);
                    const amountLines = await total.evaluate(element => {
                        const range = document.createRange();
                        range.selectNodeContents(element);
                        return range.getClientRects().length;
                    });
                    check(amountLines === 1, `approved ${width}: total remains on one line`);
                    if (width === 1200) {
                        const [rateBox, paidBox, totalBox] = await Promise.all([rate.boundingBox(), paid.boundingBox(), total.boundingBox()]);
                        check(rateBox && paidBox && totalBox && Math.abs(rateBox.y - paidBox.y) < 6 && paidBox.x >= rateBox.x + rateBox.width && totalBox.x > paidBox.x + paidBox.width, 'approved desktop: rate, badge and total match the mockup row');
                    }
                }
                if (name === 'pending' || name === 'approved') {
                    const inTime = page.locator('.bbe-check-in-time');
                    const outTime = page.locator('.bbe-check-out-time');
                    check(await inTime.isVisible() && await inTime.innerText() === 'From 3:00 PM' && await outTime.isVisible() && await outTime.innerText() === 'By 11:00 AM', `${name} ${width}: the two arrival/departure instructions are visible`);
                    const positions = await page.locator('.bbe-stay-card-date').evaluateAll(cells => cells.map(cell => ({
                        date: cell.querySelector('strong').getBoundingClientRect().bottom,
                        time: cell.querySelector('.bbe-check-in-time, .bbe-check-out-time').getBoundingClientRect().top,
                    })));
                    check(positions.length === 2 && positions.every(position => position.time >= position.date), `${name} ${width}: instructions sit below their dates`);
                    const timeLines = await page.locator('.bbe-check-in-time, .bbe-check-out-time').evaluateAll(elements => elements.map(element => {
                        const range = document.createRange();
                        range.selectNodeContents(element);
                        return range.getClientRects().length;
                    }));
                    check(timeLines.length === 2 && timeLines.every(lines => lines === 1), `${name} ${width}: default times remain on one line`);
                }
                if ((name === 'approved' || name === 'declined') && width === 375) {
                    const statusLines = await page.locator(name === 'approved' ? '.bbe-approved-total' : '.bbe-status-strip-value').evaluate(element => {
                        const range = document.createRange();
                        range.selectNodeContents(element);
                        return range.getClientRects().length;
                    });
                    check(statusLines <= (name === 'approved' ? 1 : 2), `${name} ${width}: status text does not break mid-word`);
                    check(await page.locator('.bbe-footer-link').evaluate(element => {
                        const range = document.createRange();
                        range.selectNodeContents(element.querySelector('a'));
                        return range.getClientRects().length === 1;
                    }), `${name} ${width}: footer link remains on one line`);
                }
                if (name === 'declined') {
                    const link = page.getByRole('link', { name: /Browse Available Suites/ });
                    check(await link.isVisible() && /^https?:/.test(await link.getAttribute('href')), `decline ${width}: browse action is visible and linked`);
                    check(await page.locator('.bbe-alternatives-card').isVisible() && await page.locator('.bbe-check-in-time, .bbe-check-out-time').count() === 0, `decline ${width}: alternate-suites panel is shown without confirmed arrival times`);
                    check(await link.evaluate(element => getComputedStyle(element.parentElement).backgroundColor) === 'rgb(16, 34, 118)', `decline ${width}: browse action matches the navy mockup`);
                }
                if (screenshotDir && (width === 1200 || width === 375 || (width === 320 && ['admin', 'pending', 'approved', 'declined'].includes(name))) && name !== 'long-admin') {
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
            check(await page.evaluate(() => getComputedStyle(document.body).backgroundColor === 'rgb(207, 204, 217)' && getComputedStyle(document.body.querySelector(':scope > table')).backgroundColor === 'rgb(207, 204, 217)'), `${name}: the background survives when head styles are stripped`);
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

        // If a suite's rate is unavailable, keep the paid badge but never
        // fabricate a zero total or break the layout.
        const unpriced = fs.readFileSync(path.join(dir, 'approved-unpriced.html'), 'utf8').replace(
            /src="cid:bbe-email-([a-z-]+)@bluebird-booking"/g,
            (_match, icon) => `src="https://fixture.invalid/public/images/email/${icon}.png"`
        );
        for (const width of [1200, 375, 320]) {
            await page.setViewportSize({ width, height: 900 });
            await page.setContent(unpriced, { waitUntil: 'load' });
            check(await page.locator('.bbe-paid-badge').isVisible() && await page.locator('.bbe-approved-rate, .bbe-approved-total').count() === 0, `unpriced approval ${width}: paid badge stays visible without invented prices`);
            const dims = await measure(page);
            check(dims.scroll <= width + 1 && dims.outliers.length === 0, `unpriced approval ${width}: content fits: ${JSON.stringify(dims)}`);
        }

        const largePrice = fs.readFileSync(path.join(dir, 'approved-large.html'), 'utf8').replace(
            /src="cid:bbe-email-([a-z-]+)@bluebird-booking"/g,
            (_match, icon) => `src="https://fixture.invalid/public/images/email/${icon}.png"`
        );
        for (const width of [1200, 375, 320]) {
            await page.setViewportSize({ width, height: 900 });
            await page.setContent(largePrice, { waitUntil: 'load' });
            const total = page.locator('.bbe-approved-total');
            const lines = await total.evaluate(element => {
                const range = document.createRange();
                range.selectNodeContents(element);
                return range.getClientRects().length;
            });
            check(await total.innerText() === '$29,997.00' && lines === 1, `large approval ${width}: amount stays on one line`);
            const dims = await measure(page);
            check(dims.scroll <= width + 1 && dims.outliers.length === 0, `large approval ${width}: content fits: ${JSON.stringify(dims)}`);
        }

        // Render the actual settings form with the plugin's admin CSS (and
        // WordPress's input sizing) to ensure the new controls fit and edit.
        const settingsHtml = fs.readFileSync(path.join(dir, 'settings.html'), 'utf8');
        const adminCss = fs.readFileSync(path.resolve(__dirname, '../../Milestone-2/admin/css/admin.css'), 'utf8');
        for (const width of [1200, 375, 320]) {
            await page.setViewportSize({ width, height: 900 });
            await page.setContent(`<style>input,select,textarea,button { box-sizing: border-box; } ${adminCss}</style>${settingsHtml}`);
            const checkIn = page.locator('input[name="check_in_time"]');
            const checkOut = page.locator('input[name="check_out_time"]');
            const number = page.locator('input[name="min_stay_nights"]');
            const bounds = await Promise.all([checkIn.boundingBox(), checkOut.boundingBox(), number.boundingBox()]);
            check(bounds.every(box => box && box.width >= 150 && box.height >= 36 && box.x >= 0 && box.x + box.width <= width + 1), `settings ${width}: arrival controls fit and remain usable`);
            check(Math.abs(bounds[0].width - bounds[2].width) < 2 && Math.abs(bounds[1].width - bounds[2].width) < 2, `settings ${width}: time inputs match other booking rule fields`);
            check(await checkIn.inputValue() === '15:00' && await checkOut.inputValue() === '11:00', `settings ${width}: default local times are visible`);
            await checkIn.fill('16:30');
            await checkOut.fill('10:15');
            check(await checkIn.inputValue() === '16:30' && await checkOut.inputValue() === '10:15', `settings ${width}: both times are editable`);
            if (width <= 375) check(bounds[1].y > bounds[0].y, `settings ${width}: time fields stack on small screens`);
        }
        console.log(`Email browser layout: ${checks} assertions passed.`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error.stack || error); process.exitCode = 1; });
