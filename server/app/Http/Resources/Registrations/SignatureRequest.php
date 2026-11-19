<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\Registrations\SignatureRequestSigner;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Events\Event;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A signature request, as the API gives it (docs/design.md AGR-6): where it stands, when it runs out, the
 * agreement it asks, whom it is for and who signs, and the class. Its secret is given once, by the press
 * that makes it, and never again. How it was sent and to which address in part, who made it, when, and when
 * it was signed are given only to a caller who reads the class's roster.
 */
final readonly class SignatureRequest implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The request's id, which alone is no credential.
     * @param  SignatureRequestStatus  $status  Where it stands now: `open` while the person can sign through it, `signed` once they did, and `ended` otherwise.
     * @param  \DateTimeInterface  $expiresAt  When it runs out.
     * @param  ?SignatureRequestAgreement  $agreement  The agreement it asks: the version signed through it once `signed`, and otherwise the current version of the waiver the class asks; null where the class asks none, or none is set up.
     * @param  string  $forName  The name of the person it is for, as the roster shows it.
     * @param  SignatureRequestSigner  $signer  Who signs: `person` for the person themselves, `guardian` for a parent or guardian of a person under 18.
     * @param  SignatureRequestEvent  $event  The class, and the meeting the person waits at.
     * @param  ?string  $secret  A code's secret, 256 random bits, which with its id is the credential the person signs with: given only by the press that made it, and left out of every other answer.
     * @param  ?PublicId  $eventCheckInId  The check-in that waits on the waiver.
     * @param  ?SignatureRequestDelivery  $delivery  How it reaches the person.
     * @param  ?PersonSummary  $createdBy  The instructor or admin who made it; null where the caller may not see their name.
     * @param  ?\DateTimeInterface  $createdAt  When it was made.
     * @param  ?string  $addressHint  The address an email went to, in part, as `s•••@g•••.com`; null for a code.
     * @param  ?bool  $addressTyped  Whether the sender typed the address an email went to; false for a code.
     * @param  ?\DateTimeInterface  $signedAt  When the agreement was signed through it; null until it is.
     * @param  ?Event  $record  The class, which the roster's fields are asked of; never written in the answer.
     */
    public function __construct(
        public PublicId $id,
        public SignatureRequestStatus $status,
        public \DateTimeInterface $expiresAt,
        public ?SignatureRequestAgreement $agreement,
        public string $forName,
        public SignatureRequestSigner $signer,
        public SignatureRequestEvent $event,
        #[MayBeLeftOut] public ?string $secret = null,
        #[ShownWith(Permission::EventsRosterView)] public ?PublicId $eventCheckInId = null,
        #[ShownWith(Permission::EventsRosterView)] public ?SignatureRequestDelivery $delivery = null,
        #[ShownWith(Permission::EventsRosterView)] public ?PersonSummary $createdBy = null,
        #[ShownWith(Permission::EventsRosterView)] public ?\DateTimeInterface $createdAt = null,
        #[ShownWith(Permission::EventsRosterView)] public ?string $addressHint = null,
        #[ShownWith(Permission::EventsRosterView)] public ?bool $addressTyped = null,
        #[ShownWith(Permission::EventsRosterView)] public ?\DateTimeInterface $signedAt = null,
        private ?Event $record = null,
    ) {}

    /**
     * The class, whose roster the fields shown with a permission are asked of.
     */
    #[\Override]
    public function shownFor(): ?Event
    {
        return $this->record;
    }
}
