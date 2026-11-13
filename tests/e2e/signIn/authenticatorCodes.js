// The codes an authenticator app makes (RFC 6238: thirty-second steps, six digits, HMAC-SHA-1), so a spec
// can type what a person's app would show for a secret the sign-in pages gave.

import { createHmac } from 'node:crypto';

/** The characters of base32 (RFC 4648), in order. */
const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/**
 * The bytes a base32 secret stands for.
 *
 * @param {string} secret The secret, as the page shows it; spaces do not matter.
 * @returns {Buffer} The bytes.
 */
function secretBytes(secret) {
    let bits = '';
    for (const character of secret.replace(/\s+/g, '').toUpperCase()) {
        bits += BASE32.indexOf(character).toString(2).padStart(5, '0');
    }
    const bytes = [];
    for (let i = 0; i + 8 <= bits.length; i += 8) {
        bytes.push(parseInt(bits.slice(i, i + 8), 2));
    }
    return Buffer.from(bytes);
}

/**
 * The code an app shows for a secret, for the time step now plus a number of steps.
 *
 * @param {string} secret The secret, in base32.
 * @param {number} [steps] Steps from now: 1 for the next code, so a test can use a code its set-up did not.
 * @returns {string} Six digits.
 */
export function authenticatorCode(secret, steps = 0) {
    const counter = Math.floor(Date.now() / 30000) + steps;
    const message = Buffer.alloc(8);
    message.writeBigUInt64BE(BigInt(counter));
    const digest = createHmac('sha1', secretBytes(secret)).update(message).digest();
    const offset = digest[digest.length - 1] & 0x0f;
    const value = (digest.readUInt32BE(offset) & 0x7fffffff) % 1000000;
    return String(value).padStart(6, '0');
}
