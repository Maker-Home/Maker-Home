<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Http\Resources\Reference;
use App\Models\Broadcasts\Broadcast;
use App\Models\Notifications\Message;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One message to a person, as the API gives it (docs/design.md MSG-8, NTF-8): the notification, the
 * channel, when it was sent, its delivery state, whether it was a test an admin sent themselves, and the
 * broadcast it was a message of, for a caller who may read broadcasts. The body is not kept, so it is not here.
 */
final readonly class MessageRecord implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $personId  Whose message it is; not a field.
     * @param  PublicId  $id  The message's id.
     * @param  ?string  $notificationKey  The notification it was, where it was one.
     * @param  Channel  $channel  The channel.
     * @param  ?\DateTimeInterface  $sentAt  When a transport took it; null when none did.
     * @param  MessageState  $state  Its delivery state.
     * @param  bool  $test  Whether it was a test an admin sent themselves (NTF-1, R81).
     * @param  ?Reference  $broadcast  The broadcast it was a message of, a test of one included (MSG-4), told only to a caller who may read broadcasts; null for a notification, and for any other caller.
     */
    public function __construct(
        private PublicId $personId,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public ?string $notificationKey,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public Channel $channel,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public ?\DateTimeInterface $sentAt,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public MessageState $state,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] public bool $test,
        #[Visibility(VisibilityClass::Messages)] #[AlwaysPresent] #[References('broadcast')] public ?Reference $broadcast,
    ) {}

    /**
     * The answer for a message.
     *
     * @param  Message  $message  The message.
     * @param  PublicId  $personId  Whose it is.
     * @param  ?Broadcast  $broadcast  The broadcast it was a message of; null for a notification.
     */
    public static function of(Message $message, PublicId $personId, ?Broadcast $broadcast = null): self
    {
        return new self($personId, $message->publicId(), $message->notification_key, $message->channel, $message->sent_at, $message->state, $message->test, $broadcast === null ? null : Reference::of($broadcast));
    }

    /**
     * The person the message was for.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
