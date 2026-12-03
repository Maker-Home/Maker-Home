<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordAnswer;
use App\Http\Resources\Messages\MessageRecord;
use App\Http\Resources\Reference;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A message an admin wrote to one person from the person's page, as the API gives it (docs/design.md ADM-2,
 * MSG-8): to whom, who wrote it, its words, when, and its deliveries, the messages its notice recorded, each
 * with its channel and state. It is read by its own permission, so its fields go with it, and its writer is a
 * reference to a person, given as every reference is (SEC-10). Each delivery is a message to the person, of
 * the messages class, so a caller not shown that class is given none.
 */
final readonly class AdminMessage implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The message's id.
     * @param  PublicId  $personId  The person it was written to.
     * @param  ?Reference  $writtenBy  Who wrote it; null where an integration key wrote it, and to a caller not given the writer's name.
     * @param  ?Reference  $writtenByIntegrationKey  The integration key that wrote it, where a key did; null where a person did.
     * @param  string  $text  What they wrote, as plain text. It is sent as written.
     * @param  \DateTimeInterface  $createdAt  When it was written.
     * @param  list<MessageRecord>  $deliveries  The messages its notice recorded, the oldest first, at most one a channel, to a caller shown the person's messages: empty while the notice is not sent yet, and where it was dropped as a repeat of one sent to the same address that day.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] public PublicId $personId,
        #[AlwaysPresent] #[References('person')] public ?Reference $writtenBy,
        #[References('integrationKey')] public ?Reference $writtenByIntegrationKey,
        #[AlwaysPresent] public string $text,
        #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[AlwaysPresent] #[Derived] public array $deliveries,
    ) {}

    /**
     * The person it was written to.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
