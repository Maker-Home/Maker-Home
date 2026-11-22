<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\MessagePlacePage;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PersistentPlaceKeeper;
use App\Contracts\Capabilities\PlaceAdditions;
use App\Contracts\Capabilities\PlaceMemberKeeper;
use App\Contracts\Capabilities\PlaceMemberPage;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\SharedPlacePoster;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PlaceMemberChange;
use App\Enums\Integrations\PlaceNotCreated;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A message transport as the core is handed it (docs/design.md INT-11): every call goes through the
 * guard, and a message on a channel or to a type of recipient the plugin does not declare is refused
 * before the plugin is asked. A message the plugin took is answered as sent even when the call ran
 * past its time, since it would go twice if it were sent again (R101). An account is looked up only of a
 * transport that declares it finds one.
 *
 * The calls of the ability to keep a place's members ({@see PlaceMemberKeeper}, SLK-4) go through the
 * guard too, and only to a transport that declares the ability and implements its calls: the core asks
 * before it relies on one, and a call to one that does not is a fault of the core's, which throws. A
 * place created is kept when the call ran past its time, since creating it again would fail on its name;
 * an addition answers exactly the accounts asked for, or is nonsense.
 *
 * The call of the ability to post to shared places ({@see SharedPlacePoster}, MSG-12) goes through the
 * guard the same way, and only to a transport that declares it: a list that is not of places, holds one
 * twice or holds more than the most is nonsense, and so is a place with a `persistentMost` from a
 * transport that does not declare it keeps persistent places.
 *
 * The calls of the ability to keep an announcement in a persistent place ({@see PersistentPlaceKeeper},
 * MSG-12) go through the guard the same way, and only to a transport that declares the ability and
 * implements its calls; a call to one that does not throws. An answer is allowed where it is a string of
 * valid UTF-8, and anything else is nonsense. An answer that ran past its time is not kept: it is a fault,
 * answered `unavailable`, and the core reads the place again on its next run.
 */
final readonly class GuardedMessageTransportPlugin implements MessageTransportInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  MessageTransportInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private MessageTransportInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'messageTransportInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Carry one message, guarded.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        if (! $this->plugin->can($message->channel->ability()) || ($message->to->isPlace() && ! $this->plugin->can(MessageTransportAbility::ToSharedPlace))) {
            return new Refusal(
                RefusalCode::NoWorkingChannel,
                "The {$this->plugin->name()} plugin does not carry that type of message.",
                "The plugin does not declare that it carries {$message->channel->value} to ".($message->to->isPlace() ? 'a shared place' : 'a person').'.',
            );
        }

        return $this->guard->call($this->plugin, 'messageTransportInterface.send', fn (): SentMessage|Refusal => $this->inner->send($message), static fn (mixed $answer): bool => $answer instanceof SentMessage, keepLateAnswer: true);
    }

    /**
     * Find the account of a person by their email address, guarded.
     *
     * @param  string  $emailAddress  The person's email address.
     *
     * @throws \LogicException When the plugin does not declare that it finds an account.
     */
    #[\Override]
    public function accountFor(string $emailAddress): string|Refusal|null
    {
        if (! $this->plugin->can(MessageTransportAbility::FindsAccountByEmail)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not find accounts.");
        }

        return $this->guard->call($this->plugin, 'messageTransportInterface.accountFor', fn (): string|Refusal|null => $this->inner->accountFor($emailAddress), static fn (mixed $answer): bool => $answer === null || (is_string($answer) && trim($answer) !== ''));
    }

    /**
     * Read one page of the places it can keep, guarded.
     *
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     *
     * @throws \LogicException When the plugin does not declare that it keeps places' members.
     */
    public function listPlaces(?string $cursor): MessagePlacePage|Refusal
    {
        $keeper = $this->keeper();

        return $this->guard->call($this->plugin, 'messageTransportInterface.listPlaces', static fn (): MessagePlacePage|Refusal => $keeper->listPlaces($cursor), static fn (mixed $answer): bool => $answer instanceof MessagePlacePage);
    }

    /**
     * Create a place, guarded.
     *
     * @param  string  $name  Its name, as a person typed it.
     * @param  bool  $private  Whether only its members see it.
     *
     * @throws \LogicException When the plugin does not declare that it keeps places' members.
     */
    public function createPlace(string $name, bool $private): MessagePlace|PlaceNotCreated|Refusal
    {
        $keeper = $this->keeper();

        return $this->guard->call(
            $this->plugin,
            'messageTransportInterface.createPlace',
            static fn (): MessagePlace|PlaceNotCreated|Refusal => $keeper->createPlace($name, $private),
            static fn (mixed $answer): bool => $answer instanceof MessagePlace || $answer instanceof PlaceNotCreated,
            keepLateAnswer: true,
        );
    }

    /**
     * Make the transport's own account a member of a place, guarded.
     *
     * @param  string  $place  The place's id.
     *
     * @throws \LogicException When the plugin does not declare that it keeps places' members.
     */
    public function joinPlace(string $place): PlaceMemberChange|Refusal
    {
        $keeper = $this->keeper();

        return $this->guard->call($this->plugin, 'messageTransportInterface.joinPlace', static fn (): PlaceMemberChange|Refusal => $keeper->joinPlace($place), static fn (mixed $answer): bool => $answer instanceof PlaceMemberChange);
    }

    /**
     * Read one page of a place's members, guarded.
     *
     * @param  string  $place  The place's id.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     *
     * @throws \LogicException When the plugin does not declare that it keeps places' members.
     */
    public function listPlaceMembers(string $place, ?string $cursor): PlaceMemberPage|Refusal
    {
        $keeper = $this->keeper();

        return $this->guard->call($this->plugin, 'messageTransportInterface.listPlaceMembers', static fn (): PlaceMemberPage|Refusal => $keeper->listPlaceMembers($place, $cursor), static fn (mixed $answer): bool => $answer instanceof PlaceMemberPage);
    }

    /**
     * Add accounts to a place, guarded. An answer that does not name exactly the accounts asked for is nonsense.
     *
     * @param  string  $place  The place's id.
     * @param  list<string>  $accounts  The accounts' addresses, each once, at most {@see PlaceAdditions::MOST}.
     *
     * @throws \LogicException When the plugin does not declare that it keeps places' members, or no
     *                         account is given, more than the most, or one twice.
     */
    public function addPlaceMembers(string $place, array $accounts): PlaceAdditions|Refusal
    {
        $keeper = $this->keeper();
        if ($accounts === [] || count($accounts) > PlaceAdditions::MOST || count(array_unique($accounts)) !== count($accounts)) {
            throw new \LogicException('An addition names 1 to '.PlaceAdditions::MOST.' accounts, each once.');
        }

        return $this->guard->call(
            $this->plugin,
            'messageTransportInterface.addPlaceMembers',
            static fn (): PlaceAdditions|Refusal => $keeper->addPlaceMembers($place, $accounts),
            static fn (mixed $answer): bool => $answer instanceof PlaceAdditions && $answer->answers($accounts),
        );
    }

    /**
     * Remove one account from a place, guarded.
     *
     * @param  string  $place  The place's id.
     * @param  string  $account  The account's address.
     *
     * @throws \LogicException When the plugin does not declare that it keeps places' members.
     */
    public function removePlaceMember(string $place, string $account): PlaceMemberChange|Refusal
    {
        $keeper = $this->keeper();

        return $this->guard->call($this->plugin, 'messageTransportInterface.removePlaceMember', static fn (): PlaceMemberChange|Refusal => $keeper->removePlaceMember($place, $account), static fn (mixed $answer): bool => $answer instanceof PlaceMemberChange);
    }

    /**
     * The shared places a post may go to, guarded.
     *
     * @return list<MessagePlace>|Refusal A refusal with code `unavailable` where the plugin refused, failed or ran out of time.
     *
     * @throws \LogicException When the plugin does not declare that it posts to shared places.
     */
    public function listPostPlaces(): array|Refusal
    {
        if (! $this->plugin->can(MessageTransportAbility::ToSharedPlace) || ! $this->inner instanceof SharedPlacePoster) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare toSharedPlace; ask before relying on it.");
        }
        $poster = $this->inner;

        return $this->guard->call($this->plugin, 'messageTransportInterface.listPostPlaces', static fn (): array|Refusal => $poster->listPostPlaces(), fn (mixed $answer): bool => $this->isPostPlaceList($answer));
    }

    /**
     * Read the text a place's persistent part holds, guarded.
     *
     * @param  string  $place  The place's id.
     *
     * @throws \LogicException When the plugin does not declare that it keeps persistent places.
     */
    public function readPersistentPlace(string $place): string|Refusal
    {
        $keeper = $this->persistentKeeper();

        return $this->guard->call($this->plugin, 'messageTransportInterface.readPersistentPlace', static fn (): string|Refusal => $keeper->readPersistentPlace($place), static fn (mixed $answer): bool => self::isText($answer));
    }

    /**
     * Write a text in a place's persistent part, guarded.
     *
     * @param  string  $place  The place's id.
     * @param  string  $text  The whole text the part is to hold.
     *
     * @throws \LogicException When the plugin does not declare that it keeps persistent places.
     */
    public function writePersistentPlace(string $place, string $text): string|Refusal
    {
        $keeper = $this->persistentKeeper();

        return $this->guard->call($this->plugin, 'messageTransportInterface.writePersistentPlace', static fn (): string|Refusal => $keeper->writePersistentPlace($place, $text), static fn (mixed $answer): bool => self::isText($answer));
    }

    /**
     * Whether the plugin keeps an announcement in a persistent place: it declares the ability.
     */
    public function keepsPersistentPlaces(): bool
    {
        return $this->plugin->can(MessageTransportAbility::KeepsPersistentPlaces) && $this->inner instanceof PersistentPlaceKeeper;
    }

    /**
     * Whether the plugin keeps the members of its places: it declares the ability.
     */
    public function keepsPlaceMembers(): bool
    {
        return $this->plugin->can(MessageTransportAbility::KeepsPlaceMembers) && $this->inner instanceof PlaceMemberKeeper;
    }

    /**
     * Whether a plugin's answer is a list of places a post may go to: each a place, each once, at most the
     * most, and none with a `persistentMost` from a plugin that does not declare it keeps persistent places.
     *
     * @param  array<array-key, mixed>|object|scalar|null  $answer  What the plugin answered, which may be anything.
     */
    private function isPostPlaceList(mixed $answer): bool
    {
        if (! is_array($answer) || ! array_is_list($answer) || count($answer) > SharedPlacePoster::MOST) {
            return false;
        }
        $persistent = $this->keepsPersistentPlaces();
        $seen = [];
        foreach ($answer as $place) {
            if (! $place instanceof MessagePlace || isset($seen[$place->place]) || (! $persistent && $place->persistentMost !== null)) {
                return false;
            }
            $seen[$place->place] = true;
        }

        return true;
    }

    /**
     * The plugin as the PHP interface of the ability's calls, stopping a call to a plugin that does not
     * declare it: the core asks before it relies on one.
     *
     * @throws \LogicException When it is not declared, or the plugin does not implement the ability's PHP interface.
     */
    private function keeper(): PlaceMemberKeeper
    {
        if (! $this->plugin->can(MessageTransportAbility::KeepsPlaceMembers) || ! $this->inner instanceof PlaceMemberKeeper) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare keepsPlaceMembers; ask before relying on it.");
        }

        return $this->inner;
    }

    /**
     * Whether a plugin's answer is a text: a string of valid UTF-8.
     *
     * @param  array<array-key, mixed>|object|scalar|null  $answer  What the plugin answered, which may be anything.
     */
    private static function isText(mixed $answer): bool
    {
        return is_string($answer) && mb_check_encoding($answer, 'UTF-8');
    }

    /**
     * The plugin as the PHP interface of the calls that keep a persistent place, stopping a call to a
     * plugin that does not declare the ability: the core asks before it relies on one.
     *
     * @throws \LogicException When it is not declared, or the plugin does not implement the ability's PHP interface.
     */
    private function persistentKeeper(): PersistentPlaceKeeper
    {
        if (! $this->plugin->can(MessageTransportAbility::KeepsPersistentPlaces) || ! $this->inner instanceof PersistentPlaceKeeper) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare keepsPersistentPlaces; ask before relying on it.");
        }

        return $this->inner;
    }
}
