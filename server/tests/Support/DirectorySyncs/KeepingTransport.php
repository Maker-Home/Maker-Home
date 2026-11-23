<?php

declare(strict_types=1);

namespace Tests\Support\DirectorySyncs;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\MessagePlacePage;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PersistentPlaceKeeper;
use App\Contracts\Capabilities\PlaceAdditions;
use App\Contracts\Capabilities\PlaceMemberKeeper;
use App\Contracts\Capabilities\PlaceMemberPage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\SharedPlacePoster;
use App\Enums\Integrations\PlaceMemberChange;
use App\Enums\Integrations\PlaceNotCreated;
use App\Support\Refusal;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * A chat transport that keeps its channels' members, for the channels part's tests (docs/design.md INT-5,
 * SLK-1): placed as a plugin folder of the test's own, so it is found, guarded and handed out by the real
 * registry, and handing every call to the test's {@see FakeMessageTransportPlugin}, which keeps the
 * places, and the text of their persistent parts, in memory.
 */
final readonly class KeepingTransport implements MessageTransportInterface, PersistentPlaceKeeper, PlaceMemberKeeper, SharedPlacePoster
{
    /**
     * @param  PluginContext  $context  Its name and its settings.
     * @param  KeptPlaces  $kept  The test's places.
     */
    public function __construct(
        private PluginContext $context,
        private KeptPlaces $kept,
    ) {}

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, "The keeping transport {$this->context->name} is ready.");
    }

    /**
     * Carry one message.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        return $this->fake()->send($message);
    }

    /**
     * The account the test named for an email address.
     *
     * @param  string  $emailAddress  The address.
     */
    #[\Override]
    public function accountFor(string $emailAddress): ?string
    {
        return $this->fake()->accountFor($emailAddress);
    }

    /**
     * The places a post may go to: those it keeps.
     *
     * @return list<MessagePlace>|Refusal
     */
    #[\Override]
    public function listPostPlaces(): array|Refusal
    {
        return $this->fake()->listPostPlaces();
    }

    /**
     * The text a place's persistent part holds.
     *
     * @param  string  $place  The place's id.
     */
    #[\Override]
    public function readPersistentPlace(string $place): string|Refusal
    {
        return $this->fake()->readPersistentPlace($place);
    }

    /**
     * Write a text in a place's persistent part.
     *
     * @param  string  $place  The place's id.
     * @param  string  $text  The text.
     */
    #[\Override]
    public function writePersistentPlace(string $place, string $text): string|Refusal
    {
        return $this->fake()->writePersistentPlace($place, $text);
    }

    /**
     * Every place it keeps.
     *
     * @param  ?string  $cursor  The page.
     */
    #[\Override]
    public function listPlaces(?string $cursor): MessagePlacePage|Refusal
    {
        return $this->fake()->listPlaces($cursor);
    }

    /**
     * Create a place.
     *
     * @param  string  $name  Its name.
     * @param  bool  $private  Whether it is private.
     */
    #[\Override]
    public function createPlace(string $name, bool $private): MessagePlace|PlaceNotCreated|Refusal
    {
        return $this->fake()->createPlace($name, $private);
    }

    /**
     * Join a place.
     *
     * @param  string  $place  The place's id.
     */
    #[\Override]
    public function joinPlace(string $place): PlaceMemberChange|Refusal
    {
        return $this->fake()->joinPlace($place);
    }

    /**
     * A place's members.
     *
     * @param  string  $place  The place's id.
     * @param  ?string  $cursor  The page.
     */
    #[\Override]
    public function listPlaceMembers(string $place, ?string $cursor): PlaceMemberPage|Refusal
    {
        return $this->fake()->listPlaceMembers($place, $cursor);
    }

    /**
     * Add accounts to a place, counted.
     *
     * @param  string  $place  The place's id.
     * @param  list<string>  $accounts  The accounts.
     */
    #[\Override]
    public function addPlaceMembers(string $place, array $accounts): PlaceAdditions|Refusal
    {
        $this->kept->additionCalls++;

        return $this->fake()->addPlaceMembers($place, $accounts);
    }

    /**
     * Remove an account from a place, counted.
     *
     * @param  string  $place  The place's id.
     * @param  string  $account  The account.
     */
    #[\Override]
    public function removePlaceMember(string $place, string $account): PlaceMemberChange|Refusal
    {
        $this->kept->removals++;

        return $this->fake()->removePlaceMember($place, $account);
    }

    /**
     * The test's transport in memory.
     *
     * @throws \LogicException When the test set none.
     */
    private function fake(): FakeMessageTransportPlugin
    {
        return $this->kept->fake ?? throw new \LogicException('The test sets the transport in memory first.');
    }
}
