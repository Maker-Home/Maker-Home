<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A form request whose body is not JSON the contract describes: it is stored as it arrives and handed to
 * a provider's own code (the contract's `x-opaqueBody`, docs/design.md INT-9). Only the incoming webhook
 * takes one. Such a request declares no body fields in its rules.
 */
interface OpaqueBodyRequest {}
