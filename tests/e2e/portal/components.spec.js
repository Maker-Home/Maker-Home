// The portal face's smoke, on a phone with touch: the component page in the portal's layout (docs/design.md
// D168).

import { smokeTest } from '../helpers/smoke.js';

smokeTest('the component page in the portal layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/portal');
