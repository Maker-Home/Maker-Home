<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A provider failed in a way it can describe (docs/design.md INT-11). The guard records it as a fault
 * of the kind `threw` with its message as the summary, so the message is written for an admin and
 * carries no secret and nothing of a message's body (LOG-3). Any other throwable is recorded by its
 * class alone, since its message may carry either.
 */
final class ProviderFailure extends \RuntimeException {}
