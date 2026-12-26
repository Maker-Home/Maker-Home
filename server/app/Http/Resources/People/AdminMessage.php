<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordResource;
use App\Enums\Notifications\AdminMessageSentAs;
use App\Http\Resources\Reference;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A message an admin wrote to one person, as the API gives it (ADM-2,
 * MSG-8): to whom, who wrote it, its words, whom it was sent as, the words the person was shown as its sender,
 * and when. Its deliveries are messages to the person, read in the one list of messages, where each names
 * this message's writer. Its writer is a reference to a person, given as every reference is (SEC-10).
 */
#[Example(['id' => 'Bs5kD8tL', 'personId' => 'Lt4wQ9zN', 'text' => 'Your locker in the wood shop is ready. The key is at the front desk.', 'sentAs' => 'organization', 'senderShown' => 'The admins', 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class AdminMessage implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The message's id.
     * @param  PublicId  $personId  The person it was written to.
     * @param  ?Reference  $writtenBy  Who wrote it; null where an integration key wrote it, and to a caller not given the writer's name.
     * @param  ?Reference  $writtenByIntegrationKey  The integration key that wrote it, where a key did; null where a person did.
     * @param  string  $text  What they wrote, as plain text. It is sent as written.
     * @param  AdminMessageSentAs  $sentAs  Whom it was sent as: the admin, or the organization's general sender.
     * @param  string  $senderShown  The words the person was shown as its sender: the writer's display name, "An admin" for an integration key, or the general sender's words as they stood when it was sent.
     * @param  \DateTimeInterface  $createdAt  When it was written.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] public PublicId $personId,
        #[AlwaysPresent] #[References('person')] public ?Reference $writtenBy,
        #[References('integrationKey')] public ?Reference $writtenByIntegrationKey,
        #[AlwaysPresent] public string $text,
        #[AlwaysPresent] public AdminMessageSentAs $sentAs,
        #[AlwaysPresent] public string $senderShown,
        #[AlwaysPresent] public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The person it was written to.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
