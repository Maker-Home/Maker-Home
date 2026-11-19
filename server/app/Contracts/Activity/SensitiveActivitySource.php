<?php

declare(strict_types=1);

namespace App\Contracts\Activity;

use App\Services\Activity\ActivityReader;

/**
 * A source of a person's activity whose look-up is recorded (docs/design.md ADM-2, ACC-13, AUD-2): asking
 * it is a reading of that person's records that the audit trail keeps, whatever it finds, as looking up a
 * person's access entries is. A source cannot write, so {@see ActivityReader} records the reading: one
 * sensitive read of the person for each call in which such a source was asked, never where the caller is
 * the person.
 */
interface SensitiveActivitySource extends ActivitySource {}
