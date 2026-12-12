<?php

declare(strict_types=1);

namespace Tests\Support\DirectorySyncs;

use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * The places every {@see KeepingTransport} of one test keeps, and what it carried (docs/design.md INT-5):
 * one in-memory transport per test, bound in the container, since the registry makes a plugin afresh for
 * each hand-out. It counts each removal it is asked for, so a test reads how many one run made.
 */
final class KeptChatChannels
{
    /** The transport in memory every placement hands its calls to; set by the test. */
    public ?FakeMessageTransportPlugin $fake = null;

    /** How many removals were asked for. */
    public int $removals = 0;

    /** How many additions were asked for, one for each call. */
    public int $additionCalls = 0;
}
