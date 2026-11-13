// The public face's smoke: the home page and the component page in the public layout, on a desktop and
// on a phone 360 pixels wide. With the portal's and the admin's, the acceptance of the kit (docs/design.md
// D168): each page passes axe, fits 360 pixels, carries the policy, sets one cookie and logs nothing.

import { smokeTest } from '../helpers/smoke.js';

smokeTest('the public home page passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/');

smokeTest('the component page in the public layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components');
