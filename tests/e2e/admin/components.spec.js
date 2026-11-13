// The admin face's smoke, on a desktop: the component page in the admin layout, which shows every
// component the admin screens use (docs/design.md D168).

import { smokeTest } from '../helpers/smoke.js';

smokeTest('the component page in the admin layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/admin');
