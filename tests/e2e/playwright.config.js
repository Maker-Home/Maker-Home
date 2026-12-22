// The browser tests' configuration (docs/codingStandards.md, Browser tests). Run it with mh test e2e
// [project], never by hand: the front builds the stage this reads from the environment (helpers/stage.js)
// and takes it down afterwards.
//
// The projects follow the faces and their screens, each in its own folder: public, admin and signIn on a
// desktop, portal on a phone with touch, tablet on a tablet, stage, the stage's own checks of the server,
// and phone, a phone 360 pixels wide that opens every view the frontend can show and holds the
// interactions only a phone has. signIn signs in on the frontend's own pages, in its dialog that confirms
// it is you, and on the server's own pages as a client that is not first-party uses them. Every project
// runs in Chromium. The setup project signs the admin and the member in once each and keeps each
// browser's state in the run's folder; the admin, portal and phone projects depend on it and start from
// that state (helpers/signIn.setup.js).
//
// The specs share one database, so they run one at a time, and a hang fails fast at ten seconds. A
// failed test keeps a screenshot and a trace; the run keeps its HTML report, which the front moves to
// tests/e2e/report/ when the run ends.

import { defineConfig, devices } from '@playwright/test';
import { stage } from './helpers/stage.js';

/** A phone 360 pixels wide, the narrowest screen a page must work on. */
const phone = {
    ...devices['Pixel 7'],
    viewport: { width: 360, height: 780 },
    screen: { width: 360, height: 780 },
    hasTouch: false,
};

export default defineConfig({
    workers: 1,
    fullyParallel: false,
    retries: 0,
    forbidOnly: true,
    timeout: 10_000,
    expect: { timeout: 5_000 },
    outputDir: stage.resultsFolder,
    reporter: [['list'], ['html', { outputFolder: stage.reportFolder, open: 'never' }]],
    globalSetup: './helpers/setup.js',
    use: {
        baseURL: stage.frontendUrl,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        // The kit's stylesheet scrolls smoothly unless the person asks for less motion, and a control
        // still sliding under a smooth scroll is never stable enough to press.
        contextOptions: { reducedMotion: 'reduce' },
    },
    // The public project runs last: its specs fill the shared calendar with hundreds of sessions and the
    // payments list with their purchases, and the portal's home, the admin's lists and the phone's views,
    // which draw them, then take a phone or a desktop longer than a test's ten seconds to draw and check.
    projects: [
        { name: 'setup', testDir: './helpers', testMatch: /signIn\.setup\.js$/, use: { ...devices['Desktop Chrome'] } },
        { name: 'portal', testDir: './portal', dependencies: ['setup'], use: { ...phone, hasTouch: true, storageState: stage.memberState } },
        { name: 'admin', testDir: './admin', dependencies: ['setup'], use: { ...devices['Desktop Chrome'], storageState: stage.adminState } },
        { name: 'tablet', testDir: './tablet', use: { ...devices['Galaxy Tab S4'] } },
        { name: 'stage', testDir: './stage', use: { ...devices['Desktop Chrome'] } },
        { name: 'signIn', testDir: './signIn', use: { ...devices['Desktop Chrome'] } },
        { name: 'phone', testDir: './phone', dependencies: ['setup'], use: phone },
        { name: 'public', testDir: './public', use: { ...devices['Desktop Chrome'] } },
    ],
});
