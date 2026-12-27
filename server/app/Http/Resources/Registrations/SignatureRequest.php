<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\Registrations\SignatureRequestState;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A signature request, as the API gives it (AGR-6, MEM-22): where it stands, when it runs out, the
 * agreement it asks, whom it is for, the parts its agreement takes for them and who still signs it, and the
 * session, which a request made for a person at onboarding has none of, or, for one made at a check-in
 * tablet, what the tablet's place still asks. Its secret is given once, by the press that makes it, and
 * never again. How it was sent and to which address in part, who made it, when, and when it was signed are
 * given only to a caller who reads the session's roster or records paper signatures, asked of the session
 * for a check-in's request and of the person for a request made for a person.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'open', 'expiresAt' => '2030-05-04T19:30:00Z', 'forName' => 'Sample Member', 'stillToSign' => ['person'], 'signers' => ['person'], 'checkInId' => null, 'delivery' => 'email', 'createdAt' => '2030-01-15T14:05:00Z', 'addressHint' => 'm•••@•••.org', 'addressTyped' => false, 'signedAt' => null])]
final readonly class SignatureRequest implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The request's id, which alone is no credential.
     * @param  SignatureRequestState  $state  Where it stands now: `open` while the person can sign through it, `signed` once a signature through it made them current, and `ended` otherwise. A request for a person under 18 stays `open` after the first of their two parts, so the second is signed through it too.
     * @param  \DateTimeInterface  $expiresAt  When it runs out.
     * @param  ?SignatureRequestAgreement  $agreement  The agreement it asks: the version signed through it once `signed`, and otherwise the current version of the document the session asks that it was made for, or for a request made for a person of its own agreement; null where the session asks none, or none is set up.
     * @param  string  $forName  The display name of the person it is for.
     * @param  list<AgreementSigner>  $stillToSign  Who still signs the agreement it asks for its person, now: `person`, the person themselves, and for a person under 18 `guardian`, a parent or guardian, each until their part counts. An adult's is `person` alone; empty once the person is current, and where it asks no agreement.
     * @param  list<AgreementSigner>  $signers  The parts the agreement it asks takes for its person now, in this order: `person` alone for an adult, and `person` then `guardian` for a person under 18. `stillToSign` is always among them, so each part not in it is signed. Empty where it asks no agreement.
     * @param  ?SignatureRequestSession  $session  The session the person waits at; null for a request made for a person.
     * @param  ?SignatureRequestPlace  $place  Where the request was made at a check-in tablet from a badge or a session pass scanned there, whether or not the tablet is pointed at a session: what the tablet's place still asks the person to sign. Null for any other request.
     * @param  ?string  $secret  A code's secret, 256 random bits, which with its id is the credential the person signs with: given only by the press that made it, and left out of every other answer.
     * @param  ?PublicId  $checkInId  The check-in that waits to sign; null for a request made for a person.
     * @param  ?SignatureRequestDelivery  $delivery  How it reaches the person.
     * @param  ?Reference  $createdBy  The instructor or admin who made it; null to a caller not signed in.
     * @param  ?\DateTimeInterface  $createdAt  When it was made.
     * @param  ?string  $addressHint  The address an email went to, in part, as `s•••@g•••.com`; null for a code.
     * @param  ?bool  $addressTyped  Whether the sender typed the address an email went to; false for a code.
     * @param  ?\DateTimeInterface  $signedAt  When the agreement was signed through it; null until it is.
     * @param  ?Reference  $createdByIntegrationKey  The integration key that made it, where a key did; null where a person did.
     * @param  Session|Person|null  $record  The session, or for a request made for a person the person, which the fields shown with a permission are asked of; never written in the answer.
     */
    public function __construct(
        public PublicId $id,
        public SignatureRequestState $state,
        public \DateTimeInterface $expiresAt,
        public ?SignatureRequestAgreement $agreement,
        public string $forName,
        #[AtMost(AgreementSigner::class)] public array $stillToSign,
        #[AtMost(AgreementSigner::class)] public array $signers,
        public ?SignatureRequestSession $session,
        public ?SignatureRequestPlace $place,
        #[MayBeLeftOut] public ?string $secret = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView, Permission::MembersSignatureRequestView)] public ?PublicId $checkInId = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView, Permission::MembersSignatureRequestView)] public ?SignatureRequestDelivery $delivery = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView, Permission::MembersSignatureRequestView)] #[References('person')] public ?Reference $createdBy = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView, Permission::MembersSignatureRequestView)] public ?\DateTimeInterface $createdAt = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView, Permission::MembersSignatureRequestView)] public ?string $addressHint = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView, Permission::MembersSignatureRequestView)] public ?bool $addressTyped = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView, Permission::MembersSignatureRequestView)] public ?\DateTimeInterface $signedAt = null,
        #[References('integrationKey')] public ?Reference $createdByIntegrationKey = null,
        private Session|Person|null $record = null,
    ) {}

    /**
     * The class, whose roster the fields shown with a permission are asked of, or the person a request made
     * for a person is for.
     */
    #[\Override]
    public function shownFor(): Session|Person|null
    {
        return $this->record;
    }
}
