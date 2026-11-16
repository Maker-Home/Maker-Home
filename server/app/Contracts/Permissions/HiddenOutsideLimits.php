<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * A record a limited holding can reach whose being there is not told to a holder whose limits do not
 * cover it (docs/design.md PRM-5, SEC-10): a tool, an area or a piece of hardware, under the area it
 * belongs to. Where the caller holds the permission only under limits and the record is under none of
 * them, the permission function answers that it is not found, exactly as for one that does not exist,
 * and not that a permission is missing, so an area's steward cannot count the records outside it.
 */
interface HiddenOutsideLimits extends LimitedRecord {}
