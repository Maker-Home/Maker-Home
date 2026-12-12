<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Support\Refusal;

/**
 * What every {@see RecordingTransport} of one test carried, the addresses the test makes them refuse,
 * find unavailable for a number of tries, or throw for, the accounts they find by email address, the
 * places a post may go to at each, and the persistent places a {@see RecordingPersistentTransport} keeps,
 * with every read and write of them (docs/design.md INT-5, MSG-12): one per test,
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

    /** @var array<string, list<MessageDestination>> The places a post may go to, by the name of the transport that lists them; none for a transport not named. */
    public array $destinations = [];

    /** How many times a transport was asked the places a post may go to. */
    public int $destinationsAsked = 0;

    /** @var list<int> How many transactions were open on the database each time a transport was asked the places a post may go to, in order. */
    public array $destinationsLevels = [];

    /** @var mixed What every transport answers when it is asked the places a post may go to, in place of the places named for it, whatever its contract allows; null for those. */
    public mixed $destinationsAnswer = null;

    /** Whether every transport throws when it is asked the places a post may go to, as an outside system's client can. */
    public bool $destinationsThrow = false;

    /** @var array<string, string> The text each persistent place holds, by the place's id; each is listed with the most characters below. */
    public array $persistent = [];

    /** The most characters each persistent place holds, as listed; a longer text is refused at a write. */
    public int $descriptionMaxLength = 250;

    /** @var list<string> Every persistent place read, by its id, in order. */
    public array $persistentReads = [];

    /** @var list<array{place: string, text: string}> Every write of a persistent place, the text as handed, in order. */
    public array $persistentWrites = [];

    /** What every read and write of a persistent place answers while it is set; null for none. */
    public ?Refusal $persistentRefusal = null;

    /** What a write of a persistent place answers once it has written the text, as an outside system whose answer is lost on the way back; null for none. */
    public ?Refusal $persistentWriteLost = null;

    /** What a text written passes through before it is kept and answered, a function of the text that answers a text, as an outside system that normalizes it; null for none. */
    public ?\Closure $persistentNormalize = null;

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
            if (($carried['message']->to->address ?? $carried['message']->to->destination) === $where) {
                $found[] = $carried['message'];
            }
        }

        return $found;
    }
}
