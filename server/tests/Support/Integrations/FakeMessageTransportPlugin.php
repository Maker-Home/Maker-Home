<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\MessagePlacePage;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PlaceAdditions;
use App\Contracts\Capabilities\PlaceMemberKeeper;
use App\Contracts\Capabilities\PlaceMemberPage;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\SharedPlacePoster;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\PlaceMemberChange;
use App\Enums\Integrations\PlaceNotCreated;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A working message transport in memory (docs/design.md INT-5): it carries email, text and chat to a person
 * or a shared place, and keeps every message it is handed, a repeated idempotency key included, since a
 * transport keeps no answer of its own (R101): a core that handed one message over twice shows two. An
 * address the test refuses is refused as the outside system would refuse it. It finds the accounts the
 * test names by their email address, and none for an address the test gives two accounts. It keeps the
 * members of the places a test gives it, or that it is asked to create, all on one page; it refuses the
 * accounts a test names as not allowed, and answers every call about places as unavailable while a test
 * says it is down. A post may go to each place it keeps, the first {@see SharedPlacePoster::MOST} of them.
 */
final class FakeMessageTransportPlugin implements MessageTransportInterface, PlaceMemberKeeper, PluginFactReporter, SharedPlacePoster
{
    /** Its own account, a member of every place it creates or joins. */
    public const string OWN_ACCOUNT = 'fake-app';

    /** @var array<string, array{name: string, private: bool, members: list<string>}> The places it keeps, by their ids. */
    public array $places = [];

    /** @var list<string> The accounts it is not allowed to add or remove. */
    public array $notAllowed = [];

    /** Whether every call about places is answered as unavailable. */
    public bool $down = false;

    /** @var list<array{message: OutgoingMessage, sent: SentMessage}> Every message it carried, in order. */
    public array $carried = [];

    /** @var list<string> The addresses it refuses. */
    private array $refused = [];

    /**
     * @param  ClockInterface  $clock  When a message is taken.
     * @param  array<string, string|list<string>>  $accounts  The accounts it finds, by their email address; an address
     *                                                        more than one account has is given them all.
     */
    public function __construct(
        private readonly ClockInterface $clock,
        public array $accounts = [],
    ) {}

    /**
     * The channels it carries.
     *
     * @return list<MessageChannel>
     */
    public static function channels(): array
    {
        return MessageChannel::cases();
    }

    /**
     * Refuse an address from now on.
     *
     * @param  string  $address  The address.
     */
    public function refuse(string $address): void
    {
        $this->refused[] = $address;
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The fake transport is ready.');
    }

    /**
     * Carry one message, every time it is handed one.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if ($message->to->address !== null && in_array($message->to->address, $this->refused, true)) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'That address does not take messages.', 'The fake refuses this address.');
        }
        $sent = new SentMessage('fake-'.(count($this->carried) + 1), CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
        $this->carried[] = ['message' => $message, 'sent' => $sent];

        return $sent;
    }

    /**
     * The account the test named for an email address; none for an address more than one account has.
     *
     * @param  string  $emailAddress  The address.
     */
    #[\Override]
    public function accountFor(string $emailAddress): ?string
    {
        $found = $this->accounts[$emailAddress] ?? null;

        return is_array($found) ? null : $found;
    }

    /**
     * Every place it keeps, on one page.
     *
     * @param  ?string  $cursor  Never given back, since there is one page.
     */
    #[\Override]
    public function listPlaces(?string $cursor): MessagePlacePage|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        if ($cursor !== null) {
            return new Refusal(RefusalCode::Malformed, 'The page asked for is not one the fake gave.', 'The fake has one page.');
        }
        $places = [];
        foreach ($this->places as $id => $place) {
            $places[] = new MessagePlace((string) $id, $place['name'], $place['private']);
        }

        return new MessagePlacePage($places, null);
    }

    /**
     * The places a post may go to: those it keeps, in the order they were given, at most the most.
     *
     * @return list<MessagePlace>|Refusal
     */
    #[\Override]
    public function listPostPlaces(): array|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        $places = [];
        foreach (array_slice($this->places, 0, self::MOST, true) as $id => $place) {
            $places[] = new MessagePlace((string) $id, $place['name'], $place['private']);
        }

        return $places;
    }

    /**
     * Create a place with its own account in it; a name a place has is taken.
     *
     * @param  string  $name  Its name.
     * @param  bool  $private  Whether it is private.
     */
    #[\Override]
    public function createPlace(string $name, bool $private): MessagePlace|PlaceNotCreated|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        if (in_array($name, array_column($this->places, 'name'), true)) {
            return PlaceNotCreated::NameTaken;
        }
        $id = 'fake-place-'.(count($this->places) + 1);
        $this->places[$id] = ['name' => $name, 'private' => $private, 'members' => [self::OWN_ACCOUNT]];

        return new MessagePlace($id, $name, $private);
    }

    /**
     * Join a place it keeps; one it does not is not allowed.
     *
     * @param  string  $place  The place's id.
     */
    #[\Override]
    public function joinPlace(string $place): PlaceMemberChange|Refusal
    {
        return $this->change($place, self::OWN_ACCOUNT, true);
    }

    /**
     * Every member of a place it keeps, on one page.
     *
     * @param  string  $place  The place's id.
     * @param  ?string  $cursor  Never given back, since there is one page.
     */
    #[\Override]
    public function listPlaceMembers(string $place, ?string $cursor): PlaceMemberPage|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        if (! isset($this->places[$place])) {
            return new Refusal(RefusalCode::NoWorkingChannel, 'The fake does not keep this place.', 'The fake has no such place.');
        }

        return $cursor === null ? new PlaceMemberPage($this->places[$place]['members'], null) : new Refusal(RefusalCode::Malformed, 'The page asked for is not one the fake gave.', 'The fake has one page.');
    }

    /**
     * Add accounts to a place, but those a test names as not allowed.
     *
     * @param  string  $place  The place's id.
     * @param  list<string>  $accounts  The accounts, each once.
     *
     * @throws \InvalidArgumentException When no account is given, more than the most, or one twice.
     */
    #[\Override]
    public function addPlaceMembers(string $place, array $accounts): PlaceAdditions|Refusal
    {
        if ($accounts === [] || count($accounts) > PlaceAdditions::MOST || count(array_unique($accounts)) !== count($accounts)) {
            throw new \InvalidArgumentException('An addition names 1 to '.PlaceAdditions::MOST.' accounts, each once.');
        }
        $added = [];
        $refused = [];
        foreach ($accounts as $account) {
            $change = $this->change($place, $account, true);
            if ($change instanceof Refusal) {
                return $change;
            }
            if ($change === PlaceMemberChange::Done) {
                $added[] = $account;
            } else {
                $refused[] = $account;
            }
        }

        return new PlaceAdditions($added, $refused);
    }

    /**
     * Remove an account from a place, but one a test names as not allowed.
     *
     * @param  string  $place  The place's id.
     * @param  string  $account  The account.
     */
    #[\Override]
    public function removePlaceMember(string $place, string $account): PlaceMemberChange|Refusal
    {
        return $this->change($place, $account, false);
    }

    /**
     * Add or remove one account.
     *
     * @param  string  $place  The place's id.
     * @param  string  $account  The account.
     * @param  bool  $add  Whether to add it.
     */
    private function change(string $place, string $account, bool $add): PlaceMemberChange|Refusal
    {
        if ($this->down) {
            return self::unavailable();
        }
        if (! isset($this->places[$place]) || in_array($account, $this->notAllowed, true)) {
            return PlaceMemberChange::NotAllowed;
        }
        $members = array_values(array_diff($this->places[$place]['members'], [$account]));
        $this->places[$place]['members'] = $add ? [...$members, $account] : $members;

        return PlaceMemberChange::Done;
    }

    /**
     * The answer while it is down.
     */
    private static function unavailable(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'The fake transport is down.', 'A test says it is down.');
    }

    /**
     * It says one line of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(): array
    {
        return [new PluginFact('Type', 'A fake transport in memory')];
    }
}
