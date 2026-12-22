// The live scan panel of the roster's parts (/components/roster), the one the teaching card's scan page draws
// in the kit's modal, with its script, on a phone with touch. The camera is stood in for by a canvas's stream: the spec draws a QR code on a
// canvas with the committed encoder (public/assets/vendor/qrcode-generator/) and hands its stream to the
// page in place of the camera's. The suite's browser has no reader of its own, so the page loads the
// decoder. Scan a code opens the panel, the code read is sent and its answer drawn in place, with no load
// of the page (a mark set on the window survives), the camera kept open in the same view across the
// redraw, the same code held in view is sent once while the next code shown is sent too, the view stays
// open for the next person, and closing the panel stops the camera. A code too early is answered in the line with Check in, whose
// press confirms with no code and asks for the code again.

import { openPage } from '../../helpers/pages.js';
import { NO_STATE } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

test.use({ storageState: NO_STATE });

/** The address the live panel's form sends a code to. */
const SCAN_ADDRESS = '/components/roster/scan';

/** The milliseconds after the first answer at which the stand-in camera shows the second code. */
const SECOND_CODE_AFTER = 2500;

/**
 * The stand-in for the camera, added before any script of the page runs: getUserMedia answers a canvas's
 * stream, which draws the code in window.standIn.text, ten times a second, with the encoder once the spec
 * has loaded it. The stream is kept in window.standIn.stream so the spec can see it stopped.
 */
function standInCamera() {
    const WIDTH = 480;
    const HEIGHT = 360;
    window.standIn = { text: null, stream: null };
    navigator.mediaDevices.getUserMedia = async () => {
        const canvas = document.createElement('canvas');
        canvas.width = WIDTH;
        canvas.height = HEIGHT;
        const context = canvas.getContext('2d');
        const paint = () => {
            context.fillStyle = '#ffffff';
            context.fillRect(0, 0, WIDTH, HEIGHT);
            if (typeof window.standIn.text !== 'string' || typeof window.qrcode !== 'function') {
                return;
            }
            const code = window.qrcode(0, 'M');
            code.addData(window.standIn.text);
            code.make();
            const count = code.getModuleCount();
            const cell = Math.floor((HEIGHT - 40) / count);
            const left = Math.floor((WIDTH - cell * count) / 2);
            const top = Math.floor((HEIGHT - cell * count) / 2);
            context.fillStyle = '#000000';
            for (let row = 0; row < count; row += 1) {
                for (let column = 0; column < count; column += 1) {
                    if (code.isDark(row, column)) {
                        context.fillRect(left + column * cell, top + row * cell, cell, cell);
                    }
                }
            }
        };
        paint();
        window.setInterval(paint, 100);
        window.standIn.stream = canvas.captureStream(10);
        return window.standIn.stream;
    };
}

test('the live panel reads a code with the decoder, sends it once while it is held in view, and stops the camera when closed', async ({ page }) => {
    const sent = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === SCAN_ADDRESS) {
            sent.push(new URLSearchParams(request.postData() || '').get('credential'));
        }
    });
    await page.addInitScript(standInCamera);
    await openPage(page, '/components/roster');
    await page.addScriptTag({ url: '/assets/vendor/qrcode-generator/qrcode.js' });
    expect(await page.evaluate(() => typeof window.BarcodeDetector), 'the browser has no reader of its own').toBe('undefined');

    const live = page.getByTestId('liveScan');
    const button = live.getByRole('button', { name: 'Scan a code' });
    const view = live.getByTestId('scanPanelView');
    await expect(button, 'the panel is shown where the browser can open a camera').toBeVisible();
    await expect(button).toHaveAttribute('aria-expanded', 'false');
    await expect(view).toBeHidden();

    await page.evaluate(() => {
        window.standIn.text = 'MHP1.firstSampleCodeHeldInView';
        window.mhNotLoaded = true;
        window.mhVideo = document.querySelector('[data-testid="liveScan"] video[data-mh-scan-video]');
    });
    await button.click();

    await expect(button).toHaveAttribute('aria-expanded', 'true');
    await expect(view).toBeVisible();
    await expect(live.getByTestId('scanPanelAnswer')).toHaveText('Accepted: Sample Person is checked in.');
    expect(await page.evaluate(() => typeof window.jsQR), 'the decoder was loaded').toBe('function');
    expect(sent).toEqual(['MHP1.firstSampleCodeHeldInView']);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'the scan was answered in place, with no load').toBe(true);
    expect(await page.evaluate(() => {
        const video = document.querySelector('[data-testid="liveScan"] video[data-mh-scan-video]');
        return video === window.mhVideo && video.srcObject !== null && video.srcObject.active && !video.paused;
    }), 'the camera stays open across the check-in, in the same view').toBe(true);

    await page.evaluate((after) => {
        window.setTimeout(() => {
            window.standIn.text = 'MHP1.secondSampleCodeShownNext';
        }, after);
    }, SECOND_CODE_AFTER);
    await expect.poll(() => sent.length, { timeout: 6_000 }).toBe(2);
    expect(sent, 'the code held in view was sent once, and the next code once').toEqual(['MHP1.firstSampleCodeHeldInView', 'MHP1.secondSampleCodeShownNext']);
    await expect(view, 'the view stays open for the next person').toBeVisible();

    await button.click();
    await expect(button).toHaveAttribute('aria-expanded', 'false');
    await expect(view).toBeHidden();
    expect(await page.evaluate(() => window.standIn.stream.getTracks().every((track) => track.readyState === 'ended')), 'the camera is stopped').toBe(true);
});

test('a code too early is answered in the panel\'s line with Check in, which confirms with no code and asks for the code again', async ({ page }) => {
    const sent = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === SCAN_ADDRESS) {
            const fields = new URLSearchParams(request.postData() || '');
            sent.push({ credential: fields.get('credential'), allowEarly: fields.get('allowEarly') });
        }
    });
    await page.addInitScript(standInCamera);
    await openPage(page, '/components/roster');
    await page.addScriptTag({ url: '/assets/vendor/qrcode-generator/qrcode.js' });

    const live = page.getByTestId('liveScan');
    await page.evaluate(() => {
        window.standIn.text = 'MHP1.earlySampleCodeTooEarly';
    });
    await live.getByRole('button', { name: 'Scan a code' }).click();

    const answer = live.getByTestId('scanPanelAnswer');
    await expect(answer, 'the line the script takes in place says the server\'s words').toContainText('This class starts Friday, December 4 at 6:00 pm. Check in anyway?');
    const checkIn = answer.getByRole('button', { name: 'Check in' });
    await expect(checkIn).toBeVisible();
    expect(sent).toEqual([{ credential: 'MHP1.earlySampleCodeTooEarly', allowEarly: null }]);

    await checkIn.click();
    await expect(page.getByTestId('liveScan').getByTestId('scanPanelAnswer')).toContainText('Scan the code again to check them in.');
    expect(sent[1], 'the confirmation sends no code').toEqual({ credential: null, allowEarly: '1' });
});
