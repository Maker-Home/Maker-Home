// The stage this run drives, as mh test e2e names it (docs/codingStandards.md, Browser tests).
//
// The front starts a stage of its own for every run, a database and both apps on free ports inside the
// server container, and passes three variables into the Playwright container: the frontend's address,
// the server's address, and the run's own folder under tests/e2e/runs/, where the report, the evidence of
// failed tests, testData.json, the frontend's routes and the signed-in browsers' states go. Both addresses are names ending in .localhost, which the browser
// treats as a secure context, so the __Host- cookies are kept, and which loopback.js makes mean the
// loopback for a call from Node too: a spec uses the same two addresses whether a page or Node calls,
// and a relative address on the request fixture goes to the frontend like a page's. Nothing here has a
// default: a run started any other way stops at once and says why.

import './loopback.js';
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

export const stage = Object.freeze({
    frontendUrl: required('MH_E2E_FRONTEND_URL'),
    serverUrl: required('MH_E2E_SERVER_URL'),
    runFolder,
    reportFolder: path.join(runFolder, 'report'),
    resultsFolder: path.join(runFolder, 'results'),
    testDataFile: path.join(runFolder, 'testData.json'),
    routesFile: path.join(runFolder, 'routes.json'),
    signedInFile: path.join(runFolder, 'signedIn.json'),
    secondFactorFile: path.join(runFolder, 'secondFactorSteps.json'),
    adminState: path.join(runFolder, 'adminState.json'),
    memberState: path.join(runFolder, 'memberState.json'),
});

/** A browser's state with no cookie and nothing kept: what a spec that signs in by itself starts from. */
export const NO_STATE = Object.freeze({ cookies: [], origins: [] });

/**
 * Who the setup project signed in, by role: `admin` and `member`, each as its fixture answered it.
 *
 * @returns {Record<string, any>} The people, by role.
 */
export function readSignedIn() {
    return JSON.parse(fs.readFileSync(stage.signedInFile, 'utf8'));
}

/**
 * Record who the setup project signed in.
 *
 * @param {Record<string, any>} people The people, by role.
 */
export function writeSignedIn(people) {
    fs.writeFileSync(stage.signedInFile, `${JSON.stringify(people, null, 4)}\n`);
}

/**
 * A third name of the loopback, which the stage's server answers on its own port as it answers any name:
 * the host of a client that is not first-party, whose return address is the stage's client return page,
 * and of a page a spec draws itself on a sibling of the frontend's name. It stands under the frontend's
 * name, since a browser counts each name ending in .localhost as a site of its own: so it is the same site
 * as the frontend and neither its origin nor the sign-in pages', and a return to it crosses origins as a
 * return to a real client does.
 */
export const SIBLING_HOST = 'client.frontend.localhost';

/**
 * An address on the sibling host, on the stage's server's port.
 *
 * @param {string} path The path, with its query where it has one.
 * @returns {string} The whole address.
 */
export function siblingAddress(path) {
    const address = new URL(path, stage.serverUrl);
    address.hostname = SIBLING_HOST;
    return address.href;
}

/**
 * The hosts the browser may reach: the stage's two, and the sibling host on the server's port, each with
 * its port.
 *
 * @returns {Set<string>} Each as host:port.
 */
export function stageHosts() {
    return new Set([new URL(stage.frontendUrl).host, new URL(stage.serverUrl).host, new URL(siblingAddress('/')).host]);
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
