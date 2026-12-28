<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A plugin's call to its outside system ran out of time (INT-11). The guard records it
 * as a fault of the type `timedOut` with its message as the summary and in the detail, so it names what
 * timed out and carries no secret and nothing of a message's body.
 */
final class PluginTimedOut extends \RuntimeException {}
