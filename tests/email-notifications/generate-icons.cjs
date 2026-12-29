/**
 * Rebuild the email-safe, 4x PNG icons from these simple original vectors.
 * Runtime email delivery does not depend on sharp. See README for usage.
 */
'use strict';
const path = require('path');
const sharp = require('sharp');

const blue = '#102276';
const icons = {
    'bell-white': ['#ffffff', '<path d="M5 17.5c1.4-1.3 1.9-2.5 1.9-6V10a5.1 5.1 0 0 1 10.2 0v1.5c0 3.5.5 4.7 1.9 6H5z"/><path d="M10 20a2.2 2.2 0 0 0 4 0M3.5 8a8.7 8.7 0 0 1 2-3.4M20.5 8a8.7 8.7 0 0 0-2-3.4"/>'],
    'house-white': ['#ffffff', '<path d="M4.5 20V9.4L12 5l7.5 4.4V20H4.5z"/><path d="M9.2 20v-5.5h5.6V20M8 10.5h.01M16 10.5h.01"/>'],
    'clock-blue': [blue, '<circle cx="12" cy="12" r="8.7"/><path d="M12 7.5V12l3 1.8"/>'],
    'check-green': ['#247647', '<circle cx="12" cy="12" r="8.7"/><path d="m8 12 2.6 2.6 5.4-5.4"/>'],
    'x-red': ['#bb3936', '<circle cx="12" cy="12" r="8.7"/><path d="m9 9 6 6M15 9l-6 6"/>'],
    'person-blue': [blue, '<circle cx="12" cy="7.7" r="3.2"/><path d="M5.5 19c.3-3.1 2.8-5.3 6.5-5.3s6.2 2.2 6.5 5.3H5.5z"/>'],
    'people-blue': [blue, '<circle cx="9" cy="8" r="3"/><path d="M3 19c.3-3 2.6-5 6-5s5.7 2 6 5H3zM16 5.1a3 3 0 0 1 0 5.8M17 14c2.5.4 3.9 2.1 4 5h-3.5"/>'],
    'mail-blue': [blue, '<rect x="3.5" y="5.5" width="17" height="13" rx="1.4"/><path d="m4 7 8 6 8-6"/>'],
    'phone-blue': [blue, '<path d="M6.2 3.8 9 3.2l1.5 4.6-2.1 1.5a14 14 0 0 0 6.3 6.3l1.5-2.1 4.6 1.5-.6 2.8c-.3 1.4-1.6 2.3-3 2.1A17.6 17.6 0 0 1 4.1 6.8c-.2-1.4.7-2.7 2.1-3z"/>'],
    'note-blue': [blue, '<path d="M4 4.5h16v12H9l-4.5 3v-3H4z"/>'],
    'shield-blue': [blue, '<path d="M12 3.2 19 6v5.2c0 4.4-2.7 7.4-7 9.6-4.3-2.2-7-5.2-7-9.6V6l7-2.8z"/><path d="m8.8 11.9 2.1 2.1 4.4-4.6"/>'],
    'calendar-blue': [blue, '<rect x="4" y="6" width="16" height="14" rx="1.5"/><path d="M8 3.5v5M16 3.5v5M4 10h16M8 13.5h2M13 13.5h2M8 17h2M13 17h2"/>'],
    'arrow-white': ['#ffffff', '<path d="M4 12h15M14 7l5 5-5 5"/>'],
};
const destination = path.resolve(__dirname, '../../Milestone-2/public/images/email');
(async () => {
    for (const [name, [stroke, drawing]] of Object.entries(icons)) {
        const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="${stroke}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">${drawing}</svg>`;
        await sharp(Buffer.from(svg), { density: 384 }).resize(96, 96).png({ compressionLevel: 9 }).toFile(path.join(destination, `${name}.png`));
    }
    console.log(`Generated ${Object.keys(icons).length} email icons.`);
})().catch(error => { console.error(error); process.exitCode = 1; });
