// The content security policy check every page goes through (helpers/pages.js): it passes the policy
// the frontend sends and fails every policy that would let in inline code or another host, so a page
// with inline script cannot pass the header check, the console watch and the smoke together.

import { checkPolicyHeader } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

/** The policy the frontend sends (ContentSecurityHeaders::POLICY in the reference frontend). */
const FRONTEND_POLICY = "default-src 'self'; img-src 'self' data:; script-src 'self'; style-src 'self'; "
    + "connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

/**
 * An answer that carries a policy, as checkPolicyHeader() reads one.
 *
 * @param {string|undefined} policy The header's value; undefined for no header.
 * @returns {{ url: () => string, headers: () => Record<string, string> }} The answer.
 */
function answerWith(policy) {
    return {
        url: () => 'http://frontend.localhost/sample',
        headers: () => (policy === undefined ? {} : { 'content-security-policy': policy }),
    };
}

/**
 * The frontend's policy with one directive put in place of its own, or added.
 *
 * @param {string} name The directive.
 * @param {string|null} sources Its sources; null leaves it out.
 * @returns {string} The policy.
 */
function changed(name, sources) {
    const parts = FRONTEND_POLICY.split('; ').filter((part) => part.split(' ')[0] !== name);
    return [...parts, ...(sources === null ? [] : [`${name} ${sources}`])].join('; ');
}

test('the frontend\'s own policy passes', () => {
    expect(() => checkPolicyHeader(answerWith(FRONTEND_POLICY))).not.toThrow();
});

test('a script host a page names passes on script-src and nowhere else', () => {
    const policy = changed('script-src', "'self' https://pay.example.org");

    expect(() => checkPolicyHeader(answerWith(policy), { scriptHosts: ['https://pay.example.org'] })).not.toThrow();
    expect(() => checkPolicyHeader(answerWith(policy))).toThrow();
});

const REFUSED = [
    ['no policy at all', undefined],
    ['a nonce on script-src', changed('script-src', "'self' 'nonce-abc'")],
    ['a hash on style-src', changed('style-src', "'self' 'sha256-AAAA'")],
    ["'strict-dynamic'", changed('script-src', "'self' 'strict-dynamic'")],
    ['blob: on script-src', changed('script-src', "'self' blob:")],
    ["'unsafe-inline' on style-src", changed('style-src', "'self' 'unsafe-inline'")],
    ['a named host on script-src', changed('script-src', "'self' https://cdn.example.org")],
    ['a wildcard host on style-src', changed('style-src', "'self' *.example.org")],
    ['script-src left to a default-src that allows another host', changed('script-src', null).replace("default-src 'self'", "default-src 'self' https://cdn.example.org")],
    ['connect-src *', changed('connect-src', '*')],
    ['img-src *', changed('img-src', '*')],
    ['a worker from blob:', changed('worker-src', 'blob:')],
    ['no form-action', changed('form-action', null)],
    ['no base-uri', changed('base-uri', null)],
    ['no frame-ancestors', changed('frame-ancestors', null)],
    ["object-src 'self'", changed('object-src', "'self'")],
    ['frame-ancestors that allows another host', changed('frame-ancestors', 'https://example.org')],
];

for (const [what, policy] of REFUSED) {
    test(`a policy with ${what} fails`, () => {
        expect(() => checkPolicyHeader(answerWith(policy))).toThrow();
    });
}
