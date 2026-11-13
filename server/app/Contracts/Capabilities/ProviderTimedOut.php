<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A provider's call to its outside system ran out of time (docs/design.md INT-11). The guard records it
 * as a fault of the kind `timedOut`. Its message is recorded, so it names what timed out and carries no
 * secret and nothing of a message's body.
 */
final class ProviderTimedOut extends \RuntimeException {}
