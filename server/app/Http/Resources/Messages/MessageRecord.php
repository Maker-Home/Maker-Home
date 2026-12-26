<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageSource;
use App\Enums\Notifications\MessageState;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One message to a person, as the API gives it, a row of a list and its read alike (MSG-8,
 * NTF-8): to whom, where it came from, who it is from, the notification, the channel, its subject as it was
 * sent, when it was sent, its delivery state, whether it was a test an admin sent themselves, the broadcast it
 * was a message of, for a caller who may read broadcasts, and the registration whose thread it is of. Its read
 * gives its text as it was sent as well. It never gives the address it went to.
 */
#[Example(['id' => 'Bs5kD8tL', 'source' => 'system', 'sender' => null, 'notificationKey' => 'registrationConfirmed', 'channel' => 'email', 'subject' => 'You are registered for CNC router basics', 'createdAt' => '2030-01-15T14:05:00Z', 'sentAt' => '2030-05-04T18:30:00Z', 'state' => 'sent', 'test' => false, 'registrationId' => null, 'body' => 'You are registered for CNC router basics on Saturday at 2 PM.'])]
final readonly class MessageRecord implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  Whose message it is; not a field.
     * @param  PublicId  $id  The message's id.
     * @param  Reference  $person  The person it was sent to, given as every person is named (SEC-10).
     * @param  MessageSource  $source  Where it came from, worked out from its notification and its broadcast.
     * @param  ?Reference  $from  The person who wrote it under their own name, or who ordered the send of its broadcast; null for the system, an integration key, the organization's general sender, and a caller not given the writer's name.
     * @param  ?Reference  $fromIntegrationKey  The integration key that wrote it, or that ordered the send of its broadcast; null otherwise.
     * @param  ?string  $sender  The words shown as its sender where it names nobody, as a message an admin sent as the organization's general sender does; null otherwise.
     * @param  ?string  $notificationKey  The notification it is, for a notification's message.
     * @param  Channel  $channel  The channel.
     * @param  ?string  $subject  Its subject as it was sent, each secret it carried written as its name in brackets; null for a short version, which has none, and for a message whose content is not kept.
     * @param  \DateTimeInterface  $createdAt  When it was recorded, as it was about to be handed over: the moment a span of days filters by.
     * @param  ?\DateTimeInterface  $sentAt  When a transport took it; null when none did.
     * @param  MessageState  $state  Its delivery state.
     * @param  bool  $test  Whether it was a test an admin sent themselves (NTF-1).
     * @param  ?Reference  $broadcast  The broadcast it was a message of, a test of one included (MSG-4), told only to a caller who may read broadcasts; null for a notification, and for any other caller.
     * @param  ?PublicId  $registrationId  The registration whose thread it is of (EVT-46), from which the thread is read whole; null for any other message.
     * @param  ?string  $body  Given by the read alone.
     */
    public function __construct(
        private PublicId $personId,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public MessageSource $source,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] #[References('person')] public ?Reference $from,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] #[References('integrationKey')] public ?Reference $fromIntegrationKey,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public ?string $sender,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public ?string $notificationKey,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public Channel $channel,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public ?string $subject,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public ?\DateTimeInterface $sentAt,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public MessageState $state,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public bool $test,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] #[References('broadcast')] public ?Reference $broadcast,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public ?PublicId $registrationId,
        /** @var ?string Its text as it was sent, plain text, each secret it carried written as its name in brackets; null for a message whose content is not kept: one recorded before content was kept, and one no transport was handed. Given by the read alone. */
        #[Visibility(VisibilityClass::Messages)] #[ReadAlone] public ?string $body = null,
    ) {}

    /**
     * The person the message was for.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
