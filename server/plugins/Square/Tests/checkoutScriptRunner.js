// Runs the plugin's checkout script (../checkout.js) in a context of its own, with Square's payment form
// faked as its reference gives it, for CheckoutScriptTest: mounts it with the settings given, answers
// tokenize as the case asks, and prints, as one line of JSON, the verification details the script sent,
// what submit() answered or refused with, and what it wrote to the console. Usage: node
// checkoutScriptRunner.js <script> <case as JSON>. The case: { settings, tokenized: an answer of tokenize,
// or null for a tokenize that throws, cardFails: whether the form's card() refuses, submitFirst: whether
// submit() is pressed before mount() }.
'use strict';

const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync(process.argv[2], 'utf8');
const given = JSON.parse(process.argv[3]);
const seen = { details: null, logged: [] };
const fields = {
    attach: () => Promise.resolve(),
    tokenize: (details) => {
        seen.details = details;
        return given.tokenized === null ? Promise.reject(new Error('The form is not ready.')) : Promise.resolve(given.tokenized);
    },
};
const window = {
    Square: { payments: () => ({ card: () => (given.cardFails ? Promise.reject(new Error('The form could not be set up.')) : Promise.resolve(fields)) }) },
    console: { error: (...parts) => seen.logged.push(parts.join(' ')) },
};
vm.runInNewContext(script, { window, Promise, JSON, Array, Object, String, Error });
const plugin = window.mhCheckoutPlugin;

const answer = async () => {
    if (given.submitFirst) {
        return plugin.submit();
    }
    await plugin.mount({ textContent: '', id: '' }, given.settings).catch(() => null);

    return plugin.submit();
};

answer().then(
    (entry) => process.stdout.write(JSON.stringify({ ...seen, entry, refused: null }) + '\n'),
    (refused) => process.stdout.write(JSON.stringify({ ...seen, entry: null, refused: refused.message }) + '\n'),
);
