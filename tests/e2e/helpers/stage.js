// The stage this run drives, as mh test e2e names it (docs/codingStandards.md, Browser tests).
//
// The front starts a stage of its own for every run, a database and both apps on free ports inside the
// server container, and passes three variables into the Playwright container: the frontend's address,
// the server's address, and the run's own folder under tests/e2e/runs/, where the report, the evidence of
// failed tests and testData.json go. Both addresses are names ending in .localhost, which the browser
// treats as a secure context, so the __Host- cookies are kept. Nothing here has a default: a run started
// any other way stops at once and says why.

import fs from 'node:fs';
import path from 'node:path';

/**
 * The value of one of the stage's variables.
 *
 * @param {string} variableName The variable.
 * @returns {string} Its value.
 */
function required(variableName) {
    const value = process.env[variableName];
    if (value === undefined || value === '') {
        throw new Error(`${variableName} is not set: the browser tests run through mh test e2e, which builds their stage.`);
    }
    return value;
}

const runFolder = required('MH_E2E_RUN_FOLDER');
const serverUrl = required('MH_E2E_SERVER_URL');

/**
 * The server's address for a call made from the test itself rather than from a page. Chromium sends
 * every name ending in .localhost to the loopback by itself, but Node asks the network's DNS, where the
 * development stack gives those names to the web server, so a call from Node goes to the loopback by
 * its number.
 *
 * @param {string} address An address on a .localhost name.
 * @returns {string} The same address on 127.0.0.1.
 */
function onLoopback(address) {
    const url = new URL(address);
    url.hostname = '127.0.0.1';
    return url.origin;
}

export const stage = Object.freeze({
    frontendUrl: required('MH_E2E_FRONTEND_URL'),
    serverUrl,
    serverCallUrl: onLoopback(serverUrl),
    runFolder,
    reportFolder: path.join(runFolder, 'report'),
    resultsFolder: path.join(runFolder, 'results'),
    testDataFile: path.join(runFolder, 'testData.json'),
});

/**
 * The hosts the browser may reach: the stage's two, with their ports.
 *
 * @returns {Set<string>} Each as host:port.
 */
export function stageHosts() {
    return new Set([new URL(stage.frontendUrl).host, new URL(stage.serverUrl).host]);
}

/**
 * The ids setup made, as it wrote them. A spec reads them here and never writes an id of its own.
 *
 * @returns {Record<string, unknown>} What setup recorded, by name.
 */
export function readTestData() {
    return JSON.parse(fs.readFileSync(stage.testDataFile, 'utf8'));
}

/**
 * Record what setup made, for the specs to read.
 *
 * @param {Record<string, unknown>} made What was made, by name.
 */
export function writeTestData(made) {
    fs.writeFileSync(stage.testDataFile, `${JSON.stringify(made, null, 4)}\n`);
}
