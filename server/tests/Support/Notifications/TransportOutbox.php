<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\OutgoingMessage;

/**
 * What every {@see RecordingTransport} of one test carried, the addresses the test makes them refuse,
 * find unavailable for a number of tries, or throw for, the accounts they find by email address, and the
 * places a post may go to at each (docs/design.md INT-5): one per test,
 * bound in the container, since the registry makes a plugin afresh for each hand-out.
 */
final class TransportOutbox
{
    /** @var list<array{plugin: string, message: OutgoingMessage}> Every message carried, in order. */
    public array $carried = [];

    /** How many times a transport was handed a message, a repeat of one it carried included. */
    public int $attempts = 0;

    /** @var list<string> The addresses every transport refuses. */
    public array $refused = [];

    /** @var array<string, int> For each address, how many more times every transport cannot take a message to it now. */
    public array $unavailable = [];

    /** @var list<string> The numbers that opted out at the outside system: a text to one is taken there as a stop, through the core's replies, and refused (MSG-9). */
    public array $optedOut = [];

    /** @var list<string> The addresses for which every transport throws, as an outside system's client can. */
    public array $throwing = [];

    /** @var array<string, string|list<string>> The accounts a transport that finds accounts finds, by lower-case email address; an address more than one account has is given them all, and is answered as none (R78). */
    public array $accounts = [];

    /** @var list<string> Every email address a transport was asked to find an account for, in order. */
    public array $lookups = [];

    /** Whether every transport that finds accounts cannot be asked now. */
    public bool $findingUnavailable = false;

    /** What a test has happen at each lookup by email address, such as a clock moving on as a slow outside system's would; null for nothing. */
    public ?\Closure $onLookup = null;

    /** @var array<string, list<MessagePlace>> The places a post may go to, by the name of the transport that lists them; none for a transport not named. */
    public array $postPlaces = [];

    /** How many times a transport was asked the places a post may go to. */
    public int $postPlacesAsked = 0;

    /** @var mixed What every transport answers when it is asked the places a post may go to, in place of the places named for it, whatever its contract allows; null for those. */
    public mixed $postPlacesAnswer = null;

    /** Whether every transport throws when it is asked the places a post may go to, as an outside system's client can. */
    public bool $postPlacesThrow = false;

    /**
     * The messages carried to an address or a place.
     *
     * @param  string  $where  The address or the place.
     * @return list<OutgoingMessage>
     */
    public function to(string $where): array
    {
        $found = [];
        foreach ($this->carried as $carried) {
            if (($carried['message']->to->address ?? $carried['message']->to->place) === $where) {
                $found[] = $carried['message'];
            }
        }

        return $found;
    }
}
