// Pictures made in the browser for the specs of a picture field (referenceFrontend/public/assets/camera.js),
// so no spec carries a large file of its own: a picture of a given size, smooth or of noise (which no
// format can make small), as a PNG or a JPEG, and for a JPEG the orientation a phone records with it and
// as many bytes as a phone's file carries, held in segments a reader of the picture passes over.
// A picture field's own state is read back from the page: the file it holds and, for a picture, its size
// in pixels as the browser draws it.

/**
 * Make a picture in the page and hand it back as a file Playwright can choose in a field.
 *
 * @param {import('@playwright/test').Page} page The page, which draws it.
 * @param {{ name: string, width: number, height: number, type: string, noise?: boolean, orientation?: number, bytes?: number }} picture
 *     The picture: its name, its size in pixels as stored, `image/png` or `image/jpeg`, whether it is noise,
 *     and for a JPEG the orientation recorded with it (6 is turned a quarter to the right) and the bytes
 *     the file is made up to.
 * @returns {Promise<{ name: string, mimeType: string, buffer: Buffer }>} The file.
 */
export async function makePicture(page, picture) {
    const encoded = await page.evaluate(async ({ width, height, type, noise, orientation, bytes: wanted }) => {
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const context = canvas.getContext('2d');
        if (noise) {
            const pixels = context.createImageData(width, height);
            const random = new Uint32Array(pixels.data.buffer);
            for (let at = 0; at < random.length; at += 16384) {
                crypto.getRandomValues(random.subarray(at, Math.min(at + 16384, random.length)));
            }
            for (let at = 3; at < pixels.data.length; at += 4) {
                pixels.data[at] = 255;
            }
            context.putImageData(pixels, 0, 0);
        } else {
            const gradient = context.createLinearGradient(0, 0, width, height);
            gradient.addColorStop(0, '#1d4ed8');
            gradient.addColorStop(1, '#f59e0b');
            context.fillStyle = gradient;
            context.fillRect(0, 0, width, height);
        }
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, type, 0.95));
        let bytes = new Uint8Array(await blob.arrayBuffer());
        if (type === 'image/jpeg' && orientation) {
            // An APP1 segment of Exif with one entry, the orientation, put straight after the start of image.
            const exif = [0xFF, 0xE1, 0x00, 0x22, 0x45, 0x78, 0x69, 0x66, 0x00, 0x00, 0x49, 0x49, 0x2A, 0x00, 0x08, 0x00, 0x00, 0x00,
                0x01, 0x00, 0x12, 0x01, 0x03, 0x00, 0x01, 0x00, 0x00, 0x00, orientation, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00];
            const turned = new Uint8Array(bytes.length + exif.length);
            turned.set(bytes.subarray(0, 2), 0);
            turned.set(exif, 2);
            turned.set(bytes.subarray(2), 2 + exif.length);
            bytes = turned;
        }
        if (type === 'image/jpeg' && wanted > bytes.length) {
            // Segments of the application's own (APP15) of random bytes, as many as make the file up.
            const segments = [];
            let missing = wanted - bytes.length;
            while (missing > 4) {
                const payload = Math.min(65533, missing - 4);
                const segment = new Uint8Array(payload + 4);
                segment.set([0xFF, 0xEF, (payload + 2) >> 8, (payload + 2) & 0xFF]);
                crypto.getRandomValues(segment.subarray(4));
                segments.push(segment);
                missing -= segment.length;
            }
            const padded = new Uint8Array(bytes.length + segments.reduce((sum, one) => sum + one.length, 0));
            padded.set(bytes.subarray(0, 2), 0);
            let at = 2;
            for (const segment of segments) {
                padded.set(segment, at);
                at += segment.length;
            }
            padded.set(bytes.subarray(2), at);
            bytes = padded;
        }
        let text = '';
        for (let at = 0; at < bytes.length; at += 32768) {
            text += String.fromCharCode(...bytes.subarray(at, at + 32768));
        }
        return btoa(text);
    }, { noise: false, orientation: 0, bytes: 0, ...picture });

    return { name: picture.name, mimeType: picture.type, buffer: Buffer.from(encoded, 'base64') };
}

/**
 * What a file field holds now: the file's name, type and bytes, and for a picture its width and height
 * as the browser draws it; null where it holds none.
 *
 * @param {import('@playwright/test').Locator} field The file field.
 * @returns {Promise<{ name: string, type: string, size: number, width: number|null, height: number|null }|null>}
 */
export async function heldIn(field) {
    return field.evaluate(async (input) => {
        const file = input.files && input.files[0];
        if (!file) {
            return null;
        }
        let width = null;
        let height = null;
        if (file.type.startsWith('image/')) {
            const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
            width = bitmap.width;
            height = bitmap.height;
            bitmap.close();
        }
        return { name: file.name, type: file.type, size: file.size, width, height };
    });
}
