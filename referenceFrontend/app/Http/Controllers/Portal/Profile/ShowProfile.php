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
use App\Http\Controllers\Portal\SignInSecurity\ChangeSignInAddress;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use App\Support\Portal\AgreementDays;
use App\Support\Portal\CertificationLines;
use App\Support\Portal\EmailLines;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\PictureData;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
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
 * `hasPhoto`), to look at; under it
 * their private photo, the one the organization took, where their record says it has one (`privatePhoto`,
 * read by `readPersonPrivatePhoto`), drawn into the page alike (MEM-13, MEM-18); a refusal of either read
 * is drawn in the card. The photo is changed on the form of their details ({@see ShowProfileForm}). Their
 * values of the fields the organization defines for itself, as their record carries them (MEM-13), to look
 * at, with nothing to press: they are changed on the same form.
 *
 * The certifications they hold (POR-9, `listPersonCertificationHoldings`), each with when it ends, those
 * that have stopped counting below, muted, and a link to the refresher course where one may be renewed
 * now ({@see CertificationLines}); where the list is refused, the card says so in the server's words.
 * Under one that counts and carries permissions, what the person also loses when it runs out, by each
 * permission's short words as the holding gives them (`carriedPermissions`). Five calls, with the read of
 * the record that carries the agreements.
 *
 * The email, for a person who signs in, is one line, Email, the address they sign in with and are written
 * to, and is not a field of Edit your details (POR-9, MEM-21): its Change, the separate address for
 * messages and that address's Change and Remove stand apart from that form because each save does what the
 * record's save does not. A change of the email asks a reauthentication of its own and sends a link to the
 * new address, on a page of its own since it asks for the password ({@see ChangeSignInAddress}); a
 * separate address is sent its confirming link ({@see SetMessageEmail}); and Remove moves where the
 * messages go ({@see RemoveMessageEmail}). Which lines are drawn is {@see EmailLines}.
 *
 * Every press acts in place (public/assets/parts.js), and each form opens in the modal: Edit your details
 * and Add one redraw the two cards of details, the photo's and the fields' ({@see self::DETAILS}), Send
 * messages to a different address, its Change and Remove the card of contact details, and each
 * signing page opened from Agreements that card ({@see self::AGREEMENTS}).
 */
final readonly class ShowProfile
{
    /** The parts a save of the details form redraws: the contact details, the emergency contact, the photo's card ({@see PHOTO}) and the fields' ({@see FIELDS}). */
    public const string DETAILS = 'profileDetails profileContact '.self::PHOTO.' '.self::FIELDS;

    /** The card of the photo, a part of the page with nothing to press. */
    public const string PHOTO = 'profilePhoto';

    /** The card of the values of the fields the organization defines, a part of the page with nothing to press. */
    public const string FIELDS = 'profileFields';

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
     * @param  UrlGenerator  $urls  The page that signs an agreement, a refresher course's page, and the page that changes the email.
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
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last press left.
     */
    public function __invoke(Request $request): Response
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
            'changeEmail' => $this->urls->route('portal.security.signInAddress', [ChangeSignInAddress::FROM_FIELD => ChangeSignInAddress::FROM_PROFILE]),
            'removeEtag' => RecordTags::forForm($request, RemoveMessageEmail::FORM, $record->etag),
            'agreements' => $agreements instanceof PersonAgreementList ? array_map(fn (PersonAgreement $agreement): array => $this->agreementLine($agreement, $record->displayName), $agreements->items) : [],
            'agreementsRefused' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listPersonAgreements') : null,
            'photo' => $photo instanceof FileAnswer ? PictureData::of($photo) : null,
            'photoRefused' => $photo instanceof Refusal ? $this->refusals->forPerson($photo, 'readPersonPhoto') : null,
            'privatePhoto' => $privatePhoto instanceof FileAnswer ? PictureData::of($privatePhoto) : null,
            'privatePhotoRefused' => $privatePhoto instanceof Refusal ? $this->refusals->forPerson($privatePhoto, 'readPersonPrivatePhoto') : null,
            'fieldValues' => [...($record->nameFields ?? []), ...($record->profileFields ?? [])],
            'certifications' => $certifications instanceof CertificationHoldingList ? CertificationLines::of($certifications, $this->time->zone(), $this->urls) : [],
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
}
