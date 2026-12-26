<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\RegistrationMessageArrivedBy;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Http\Resources\Reference;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A message about a registration, as the API gives it (EVT-46): who wrote it and what they were
 * to the registration then, how it arrived, its words, how many attachments a reply carried that were not
 * kept, and when. Its writer is a reference to a person, given as every reference is (SEC-10), so the link
 * that manages a registration is given no name but its own person's. Who it was sent to, on which channel and
 * where each stands is given to a caller who reads every registration; the person and an instructor are given
 * none of it, so neither side learns the other's address or channels.
 */
#[Example(['id' => 'Bs5kD8tL', 'registrationId' => 'Wd8fJ5kE', 'writtenAs' => 'student', 'arrivedBy' => 'portal', 'text' => 'Do I need to bring my own safety glasses?', 'attachmentsDropped' => 0, 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class RegistrationMessage implements PersonRecordResource, ShownForRecord
{
    /**
     * @param  PublicId  $id  The message's id.
     * @param  PublicId  $registrationId  The registration it is about.
     * @param  ?Reference  $writtenBy  Who wrote it; null where an integration key wrote it, and to a caller not given the writer, as the link that manages the registration is given no name but its own person's.
     * @param  ?Reference  $writtenByIntegrationKey  The integration key that wrote it, where a key did; null where a person did.
     * @param  RegistrationMessageWrittenAs  $writtenAs  What the writer was to the registration when they wrote.
     * @param  RegistrationMessageArrivedBy  $arrivedBy  Whether it was written on a page or sent as a reply to a notice.
     * @param  string  $text  What they wrote, as plain text.
     * @param  int  $attachmentsDropped  How many attachments a reply carried, none of which is kept.
     * @param  \DateTimeInterface  $createdAt  When it was written.
     * @param  ?list<RegistrationMessageDelivery>  $deliveries  The notices it sent, the oldest first, each with its recipient, channel and state.
     * @param  PublicId  $personId  The person registered, whose record it is; not a field.
     * @param  ?RegistrationRecord  $record  The registration the permission of a field shown with one is asked of; not a field.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] public PublicId $registrationId,
        #[AlwaysPresent] #[References('person')] public ?Reference $writtenBy,
        #[References('integrationKey')] public ?Reference $writtenByIntegrationKey,
        #[AlwaysPresent] public RegistrationMessageWrittenAs $writtenAs,
        #[AlwaysPresent] public RegistrationMessageArrivedBy $arrivedBy,
        #[AlwaysPresent] public string $text,
        #[AlwaysPresent] public int $attachmentsDropped,
        #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[ShownWith(Permission::EventsRegistrationView)] public ?array $deliveries,
        private PublicId $personId,
        private ?RegistrationRecord $record = null,
    ) {}

    /**
     * The registration a field shown with a permission is asked of.
     */
    #[\Override]
    public function shownFor(): ?RegistrationRecord
    {
        return $this->record;
    }

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
