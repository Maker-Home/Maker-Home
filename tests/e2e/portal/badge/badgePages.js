// What the badge's specs share (`docs/reference/accessDecision.md`, ACC-5): the bench's reader, whose key the
// access check takes as a reader's; the code a badge page shows, read back exactly; a check of a code
// as the reader sends it; and what the phone keeps for its badge.

import { runFixture } from '../../helpers/fixtures.js';
import { stage } from '../../helpers/stage.js';
import { expect } from '../../helpers/watch.js';

/** The sample reader's integration key, a development value (server/database/fixtures/AccessBenchFixture.php). */
export const READER_KEY = 'mhk_devBenchRead_sampleReaderKeyForDevelopmentUse';

/** The phone's size the badge's specs use. */
export const PHONE = { width: 390, height: 844 };

/**
 * Make the bench's reader, with its key, where it is not there yet.
 *
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 */
export async function placeTheReader(request) {
    await runFixture(request, 'accessBench', 'bench');
}

/**
 * Wait until the badge page draws a code, and answer its text. The page draws the code from the key it
 * cannot read, so the text is made again here with the same key and moment, which Ed25519 signs the same
 * way every time, and is taken only where its QR code is the one drawn, module for module.
 *
 * @param {import('@playwright/test').Page} page The page, on the badge page.
 * @returns {Promise<string>} The code's text.
 */
export async function shownCode(page) {
    await expect(page.locator('.mh-badge__drawing svg path')).toHaveCount(1);
    const text = await page.evaluate(async () => {
        const record = await new Promise((resolve, reject) => {
            const opened = indexedDB.open('mhBadge', 1);
            opened.onerror = () => reject(opened.error);
            opened.onsuccess = () => {
                const read = opened.result.transaction('badge').objectStore('badge').get('phone');
                read.onsuccess = () => {
                    opened.result.close();
                    resolve(read.result);
                };
            };
        });
        const base64url = (bytes) => btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
        const payload = `${record.personId}|${record.enrollmentId}|${record.lastIssuedAt}`;
        const signature = new Uint8Array(await crypto.subtle.sign({ name: 'Ed25519' }, record.privateKey, new TextEncoder().encode(payload)));
        const candidate = `mb.v1.${base64url(new TextEncoder().encode(payload))}.${base64url(signature)}`;
        const code = window.qrcode(0, 'L');
        code.addData(candidate, 'Byte');
        code.make();
        const drawn = new Set();
        for (const run of document.querySelector('.mh-badge__drawing svg path').getAttribute('d').matchAll(/M(\d+) (\d+)h(\d+)v1h-\d+z/g)) {
            for (let step = 0; step < Number(run[3]); step += 1) {
                drawn.add(`${Number(run[2]) - 2},${Number(run[1]) - 2 + step}`);
            }
        }
        for (let row = 0; row < code.getModuleCount(); row += 1) {
            for (let column = 0; column < code.getModuleCount(); column += 1) {
                if (code.isDark(row, column) !== drawn.has(`${row},${column}`)) {
                    return null;
                }
            }
        }
        return candidate;
    });
    expect(text, 'The code drawn is the one the phone\'s key signs for its last moment.').not.toBeNull();
    return text;
}

/**
 * Send a code to the access check as the bench's reader sends what it scans.
 *
 * @param {import('@playwright/test').APIRequestContext} request The request context.
 * @param {string} code The code's text.
 * @returns {Promise<{ allowed: boolean, reason: string, line1: string, line2: string }>} The flat answer.
 */
export async function scan(request, code) {
    const answer = await request.post(`${stage.serverUrl}/api/v1/access/check`, {
        headers: { 'MH-Integration-Key': READER_KEY, Accept: 'application/json' },
        data: { credential: code, action: 'start' },
    });
    expect(answer.status(), 'The access check answers a reader').toBe(200);
    return answer.json();
}

/**
 * What the phone keeps for its badge, without its key.
 *
 * @param {import('@playwright/test').Page} page A page of the frontend.
 * @returns {Promise<?{ personId: ?string, enrollmentId: ?string, revoked: boolean, hasKey: boolean }>} Null where nothing is kept.
 */
export async function keptBadge(page) {
    return page.evaluate(() => new Promise((resolve) => {
        const opened = indexedDB.open('mhBadge');
        opened.onupgradeneeded = () => opened.transaction.abort();
        opened.onerror = () => resolve(null);
        opened.onsuccess = () => {
            const database = opened.result;
            if (!database.objectStoreNames.contains('badge')) {
                database.close();
                resolve(null);
                return;
            }
            const read = database.transaction('badge').objectStore('badge').get('phone');
            read.onsuccess = () => {
                database.close();
                const record = read.result;
                resolve(record === undefined ? null : { personId: record.personId, enrollmentId: record.enrollmentId, revoked: record.revoked === true, hasKey: record.privateKey !== undefined });
            };
        };
    }));
}
