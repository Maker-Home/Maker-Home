// The tablet's smoke until check-in and hand-over have screens of their own: the component page in the
// admin layout, at a tablet's size and with touch.

import { smokeTest } from '../helpers/smoke.js';

smokeTest('the component page in the admin layout works on a tablet', '/components/admin');
