// The browser tests' configuration (docs/codingStandards.md, Browser tests). Run it with mh test e2e
// [project], never by hand: the front builds the stage this reads from the environment (helpers/stage.js)
// and takes it down afterwards.
//
// The projects follow the faces and their screens, each in its own folder: public on a desktop and on a
// phone 360 pixels wide (two Playwright projects over the one folder, which `mh test e2e public` runs
// together), portal on a phone with touch, admin on a desktop, tablet on a tablet, stage, the stage's
// own checks of the server, and signIn, signing in on a desktop: on the frontend's own pages, in its
// dialog that confirms it is you, and on the server's own pages as a client that is not first-party uses
// them. Every project runs in Chromium.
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
    // The public projects run last: their specs fill the shared calendar with hundreds of sessions and
    // the payments list with their purchases, and the portal's home and the admin's lists, which draw
    // them, then take a phone or a desktop longer than a test's ten seconds to draw and check.
    projects: [
        { name: 'portal', testDir: './portal', use: { ...phone, hasTouch: true } },
        { name: 'admin', testDir: './admin', use: { ...devices['Desktop Chrome'] } },
        { name: 'tablet', testDir: './tablet', use: { ...devices['Galaxy Tab S4'] } },
        { name: 'stage', testDir: './stage', use: { ...devices['Desktop Chrome'] } },
        { name: 'signIn', testDir: './signIn', use: { ...devices['Desktop Chrome'] } },
        { name: 'public', testDir: './public', use: { ...devices['Desktop Chrome'] } },
        { name: 'publicPhone', testDir: './public', use: phone },
    ],
});
