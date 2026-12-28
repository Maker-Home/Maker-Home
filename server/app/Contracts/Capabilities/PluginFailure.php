<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A plugin failed in a way it can describe (INT-11). The guard records it as a fault
 * of the type `threw` with its message as the summary, so the message is written for an admin and
 * carries no secret and nothing of a message's body (LOG-3). Any throw's class and message are kept as
 * the fault's detail, stripped by the fault's rule.
 */
final class PluginFailure extends \RuntimeException {}
