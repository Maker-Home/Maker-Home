<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\AgreementSignature;
use App\ApiClient\AgreementSigner;
use App\ApiClient\ApiClient;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\FileAnswer;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\Roles\PermissionMeanings;
use App\Support\Portal\AgreementDays;
use App\Support\Portal\CertificationLines;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\PictureData;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile`: the person's own contact details and emergency contact, to keep up to date
 * (docs/design.md POR-9, `readPerson`). A person under 18 also sees their guardians, each with their name
 * and how to reach them (D186, W-87), and a guardian sees their children, each linked to the page where
 * the guardian keeps that child's details. While the import source is in charge of the details they are
 * shown and not offered to change (MIG-25).
 *
 * Their agreements, the liability waiver among them, each on one line (AGR-5, `listPersonAgreements`):
 * signed, with the day of their newest signature, or not signed, with a link to the page that signs it,
 * which comes back here. Where a newer version asks them to sign again by a day (AGR-3), the line says
 * that day while they are still current, or that they must sign again once it has come, with a link to
 * the page that signs the current version; under it each signature they gave, newest first, as a link to the page that
 * shows the text of the version signed and when (POR-9, D297). Where the list is refused, the card says
 * so in the server's words.
 *
 * Their photo, drawn into the page (`readPersonPhoto`, read only where their record says they have one,
 * `hasPhoto`), with Change and Remove, or Add a photo; under it their private photo, the one the
 * organization took, where their record says it has one (`privatePhoto`, read by
 * `readPersonPrivatePhoto`), drawn into the page alike with nothing to press (MEM-13, MEM-18); a
 * refusal of either read is drawn in the card; and their values of the fields the
 * organization defines for itself, as their record carries them (MEM-13), with Edit.
 *
 * The certifications they hold (POR-9, `listPersonCertificationHoldings`), each with when it ends, those
 * that have stopped counting below, muted, and a link to the refresher course where one may be renewed
 * now ({@see CertificationLines}); where the list is refused, the card says so in the server's words.
 * Under one that counts and carries permissions, what the person also loses when it runs out, by the
 * catalogue's names (listPermissions), read only then. Five calls, with the read of the record that
 * carries the agreements, and the catalogue's where it is read.
 *
 * Every press acts in place (public/assets/parts.js), and each form opens in the modal: Edit your details
 * and Add one redraw the two cards of details ({@see self::DETAILS}), the photo's Change, Add and Remove
 * its card ({@see self::PHOTO}), Edit and Add details the fields' card ({@see self::FIELDS}), and each
 * signing page opened from Agreements that card ({@see self::AGREEMENTS}).
 */
final readonly class ShowProfile
{
    /**
     * The parts a change of the details redraws: the contact details and the emergency contact, and the
     * photo's card, whose Remove carries the record's version tag (App\Support\Admin\RecordTags), so a
     * press there after the change sends the new one.
     */
    public const string DETAILS = 'profileDetails profileContact profilePhoto';

    /** The part a photo saved or removed redraws: the card of the photo, with the refusal of its forms. */
    public const string PHOTO = 'profilePhoto';

    /** The parts the organization's fields saved redraw: their card, and the photo's card, for its tag as for {@see DETAILS}. */
    public const string FIELDS = 'profileFields profilePhoto';

    /** The part an agreement signed from the profile redraws: the card of agreements. */
    public const string AGREEMENTS = 'profileAgreements';

    /** The card of the certifications they hold, a part of the page with nothing to press. */
    public const string CERTIFICATIONS = 'profileCertifications';

    /**
     * @param  ApiClient  $api  The API, for the two photos and the certifications.
     * @param  PortalPerson  $person  Whose profile it is.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $time  The day a signature was given or a certification revoked, in the organization's time.
     * @param  RefusalsForPeople  $refusals  A refusal of the agreements or the certifications, as the card shows it.
     * @param  UrlGenerator  $urls  The page that signs an agreement, and a refresher course's page.
     * @param  PermissionCatalogue  $catalogue  The names of the permissions a certification carries.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private Factory $views,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        // The page draws the agreements beside the record, so they come with it in one call.
        $this->person->drawsAgreements();
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', 'Profile');
        }

        $agreements = $this->person->agreements();
        $photo = $record->hasPhoto === true ? $this->api->readPersonPhoto($record->id) : null;
        $privatePhoto = $record->privatePhoto !== null ? $this->api->readPersonPrivatePhoto($record->id) : null;
        $certifications = $this->api->listPersonCertificationHoldings($record->id);

        return new Response($this->views->make('portal.profile.show', [
            'person' => $record,
            'faults' => FormFaults::fromSession($this->session),
            'agreements' => $agreements instanceof PersonAgreementList ? array_map(fn (PersonAgreement $agreement): array => $this->agreementLine($agreement, $record->displayName), $agreements->items) : [],
            'agreementsRefused' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listPersonAgreements') : null,
            'photo' => $photo instanceof FileAnswer ? PictureData::of($photo) : null,
            'photoRefused' => $photo instanceof Refusal ? $this->refusals->forPerson($photo, 'readPersonPhoto') : null,
            'privatePhoto' => $privatePhoto instanceof FileAnswer ? PictureData::of($privatePhoto) : null,
            'privatePhotoRefused' => $privatePhoto instanceof Refusal ? $this->refusals->forPerson($privatePhoto, 'readPersonPrivatePhoto') : null,
            'fieldValues' => [...($record->nameFields ?? []), ...($record->profileFields ?? [])],
            'certifications' => $certifications instanceof CertificationHoldingList ? CertificationLines::of($certifications, $this->time->zone(), $this->urls, $this->meanings($certifications)) : [],
            'certificationsRefused' => $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listPersonCertificationHoldings') : null,
        ])->render());
    }

    /**
     * One agreement's line: its title, the day it was signed, the day by which a newer version must be
     * signed, the page that signs the current version where they have not signed it or must again, whether a
     * signature of it is not counted, since it was typed before the email address was confirmed, and each
     * signature, newest first, with its version, its day and the page that shows what it signed. For a
     * person under 18, who has signed its two parts ({@see MinorSignatures}); while only a parent or
     * guardian's part is left, nothing to sign is offered, since the person has signed theirs.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     * @param  string  $name  The person's display name.
     * @return array{title: string, signedOn: ?string, signAgainBy: ?string, sign: ?string, voided: bool, minor: ?string, signatures: list<array{versionNumber: int, day: string, href: string}>}
     */
    private function agreementLine(PersonAgreement $agreement, string $name): array
    {
        $signedOn = $agreement->current ? AgreementDays::signedOn($agreement, $this->time->zone()) : null;
        $minor = MinorSignatures::sentence($agreement, $name);
        $ownSigned = $minor !== null && ! $agreement->current && ! MinorSignatures::stillToSign($agreement, AgreementSigner::Person);

        return [
            'title' => $agreement->title,
            'signedOn' => $signedOn,
            'signAgainBy' => $agreement->signAgainBy === null ? null : MembershipWords::day($agreement->signAgainBy),
            'voided' => array_filter($agreement->signatures, static fn (AgreementSignature $signature): bool => $signature->voided) !== [],
            'minor' => $minor,
            'sign' => ($agreement->current && $agreement->signAgainBy === null) || $ownSigned ? null : $this->urls->route('portal.agreements.sign', ['documentId' => $agreement->documentId, 'versionNumber' => $agreement->currentVersionNumber], false),
            'signatures' => array_map(fn (AgreementSignature $signature): array => [
                'versionNumber' => $signature->versionNumber,
                'day' => MembershipWords::day($signature->signedAt->setTimezone($this->time->zone())->format('Y-m-d')),
                'href' => $this->urls->route('portal.profile.agreement', ['signatureId' => $signature->id], false),
            ], $agreement->signatures),
        ];
    }

    /**
     * The catalogue's meaning of each permission, for what the person's holdings carry: read only where
     * one that counts carries some, and none where the catalogue may not be read, so the warning counts them.
     *
     * @param  CertificationHoldingList  $holdings  The person's holdings.
     * @return array<string, string>
     */
    private function meanings(CertificationHoldingList $holdings): array
    {
        return CertificationLines::carryAny($holdings) ? PermissionMeanings::of($this->catalogue->all()) : [];
    }
}
