<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\AffiliationList;
use App\ApiClient\AgreementSignature;
use App\ApiClient\AgreementSigner;
use App\ApiClient\ApiPool;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\FileAnswer;
use App\ApiClient\IdentityCheckList;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\PersonInclude;
use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldList;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\SignInSecurity\ChangeSignInAddress;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\IdentityDocuments;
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
 * `GET /portal/profile`: the person's own profile, a page that is its form (POR-9, MEM-13,
 * `docs/reference/frontend.md`, A record's page; `readPerson`), under the record head with Back alone, to the member's home, since no list holds it,
 * Save and Discard, and the links to its sections. A person under 18 also sees their guardians, each with
 * their name and how to reach them (W-87), and a guardian sees their children, each linked to the page
 * where the guardian keeps that child's details. While the import source is in charge of the details, what it
 * keeps is drawn disabled and the rest can be changed (MIG-25).
 * Its first section, Details, is the form, saved by the head's Save ({@see UpdateProfile}): the two names, the
 * email of a person with no sign-in, the phone, the date of birth, the postal address and the emergency
 * contact; then More about you (`listProfileFields`): one input for each field in use whose value a person
 * sees of themselves, those seen as their contact details are, never
 * the fields admins keep for their own work, each starting from the value on record; where the list is
 * refused, the card says so in the server's words and holds no field. Beside them the photo: the picture the
 * person is shown by now (`readPersonPhoto`, read only where their record gives its address, `photoUrl`), the
 * field that gives a photo, Remove my photo wherever they have a picture, and, where the organization looks
 * pictures up from Gravatar (`gravatarEnabled`), Use my Gravatar, ticked from `useGravatar`; under it their
 * private photo, the one the organization took, where their record says it has one (`privatePhoto`, read by
 * `readPersonPrivatePhoto`), to look at alone (MEM-13, MEM-18). A refusal of either picture's read is drawn in
 * the card. Where an ID check accepted the legal name (MEM-13), the person's own checks, which their record is
 * read with, give the day of the check that accepted it, which the locked field names. The date of birth is given once, by its own
 * form in the modal ({@see ShowDateOfBirthForm}), and is never a field Save sends. The form carries the
 * values it was drawn with, so a Save sends only where something was typed otherwise, and, where a later call
 * was refused after an earlier one saved, the line that says so ({@see SeveralCallSave}).
 * After the form, each section its own: Email, for a person who signs in, which shows the address they
 * sign in with and are written to, with a link to the page that changes it ({@see ChangeSignInAddress}), and
 * the separate address for messages with its own presses, which save apart from the form because each does
 * what the record's save does not ({@see SetMessageEmail}, {@see RemoveMessageEmail}; POR-9, MEM-21; which
 * lines are drawn is {@see EmailLines}); the agreements, each on one line (AGR-5, read with the record):
 * signed, with the day of their newest signature, or not signed, with a link to the page that signs it,
 * which comes back here, and where a newer version asks them to sign again by a day (AGR-3), that day while
 * they are still current, or that they must sign again once it has come, with each signature they gave,
 * newest first, as a link to the page that shows the text of the version signed and when (POR-9);
 * the certifications they hold (POR-9, the record's include of `listPersonCertificationHoldings`), each with when it ends, those
 * that have stopped counting below, muted, a link to the refresher program where one may be renewed now and
 * what the person also loses when it expires ({@see CertificationLines}); their guardians; their children.
 * Where a list is refused, its section says so in the server's words.
 * Every press acts in place (public/assets/parts.js). Save and Discard, the date of birth's form, and the
 * address for messages' forms and Remove each move the record's version tag, so each redraws the head and the
 * form, and, for a person who signs in, the section Email, whose Remove carries the tag too
 * ({@see self::redraws()}), so the page asks first where the form holds changes not saved; each signing page
 * opened from the agreements redraws that section ({@see self::AGREEMENTS}).
 */
final readonly class ShowProfile
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'profileForm';

    /** The parts every press that moves the record's version tag redraws for a person with no sign-in: the head and the part that holds the form. */
    public const string DETAILS = 'profileHead profileDetails';

    /** The parts every press that moves the record's version tag redraws for a person who signs in: the head, the form and the section Email, each of which carries the tag. */
    public const string EMAIL = self::DETAILS.' profileEmail';

    /** The part an agreement signed from the profile redraws: the section of agreements. */
    public const string AGREEMENTS = 'profileAgreements';

    /** The section of the certifications they hold, a part of the page with nothing to press. */
    public const string CERTIFICATIONS = 'profileCertifications';

    /**
     * The page's sections, by id, each with its link's words: the form's first.
     *
     * @var array<string, string>
     */
    public const array SECTIONS = [
        'detailsSection' => 'Details',
        'emailSection' => 'Email',
        'agreementsSection' => 'Agreements',
        'certificationsSection' => 'Certifications',
        'affiliationsSection' => 'Affiliations',
        'guardiansSection' => 'Your guardians',
        'childrenSection' => 'Your children',
    ];

    /** How many of the organization's fields are read: one page, which holds every one in use. */
    public const int FIELDS_READ = 100;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Whose profile it is.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $time  The day a signature was given, a certification revoked or an ID check made, in the organization's time, and whether it looks pictures up from Gravatar.
     * @param  RefusalsForPeople  $refusals  A refusal of a read, as its section shows it.
     * @param  UrlGenerator  $urls  The page that signs an agreement, a refresher program's page, the member's home and the page that changes the email.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  AdminFeedback  $feedback  Whether a later call of the last Save was refused after an earlier one saved.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private Session $session,
        private Factory $views,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last press left.
     */
    public function __invoke(Request $request): Response
    {
        // The page draws the agreements, the certifications and the ID check that accepted the legal name beside
        // the record, so they come with it in one call.
        $this->person->draws(PersonInclude::Agreements, PersonInclude::IdentityChecks, PersonInclude::CertificationHoldings, PersonInclude::Affiliations);
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', 'Profile');
        }

        $agreements = $this->person->agreements();
        $photo = $record->photoUrl !== null ? $this->pool->readPersonPhoto($record->id)->answer() : null;
        $privatePhoto = $record->privatePhoto !== null ? $this->pool->readPersonPrivatePhoto($record->id)->answer() : null;
        $certifications = $this->person->included(PersonInclude::CertificationHoldings, CertificationHoldingList::class);
        $affiliations = $this->person->included(PersonInclude::Affiliations, AffiliationList::class);
        $fields = $this->pool->listProfileFields(null, self::FIELDS_READ)->answer();
        $signsIn = $record->signInAddress !== null;

        return new Response($this->views->make('portal.profile.show', [
            'person' => $record,
            'own' => true,
            'steps' => Steps::backAlone($this->urls->route('portal.home'), 'Home'),
            'sections' => array_filter(self::SECTIONS, static fn (string $id): bool => match ($id) {
                'emailSection' => $signsIn,
                'agreementsSection' => $agreements instanceof PersonAgreementList ? $agreements->items !== [] : $agreements instanceof Refusal,
                'guardiansSection' => ($record->guardians ?? []) !== [],
                'childrenSection' => ($record->guardianOf ?? []) !== [],
                default => true,
            }, ARRAY_FILTER_USE_KEY),
            'faults' => FormFaults::fromSession($this->session),
            'form' => UpdateProfile::FORM,
            'etag' => RecordTags::forForm($request, UpdateProfile::FORM, $record->etag),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'acceptedOn' => $this->acceptedOn($record),
            'changeEmail' => $this->urls->route('portal.security.signInAddress', [ChangeSignInAddress::FROM_FIELD => ChangeSignInAddress::FROM_PROFILE]),
            'removeEtag' => RecordTags::forForm($request, RemoveMessageEmail::FORM, $record->etag),
            'agreements' => $agreements instanceof PersonAgreementList ? array_map(fn (PersonAgreement $agreement): array => $this->agreementLine($agreement, $record->displayName), $agreements->items) : [],
            'agreementsRefused' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listPersonAgreements') : null,
            'photo' => $photo instanceof FileAnswer ? PictureData::of($photo) : null,
            'photoRefused' => $photo instanceof Refusal ? $this->refusals->forPerson($photo, 'readPersonPhoto') : null,
            'photoRemovable' => $record->photoUrl !== null,
            'gravatarOffered' => $this->time->organization()?->gravatarEnabled === true,
            'privatePhoto' => $privatePhoto instanceof FileAnswer ? PictureData::of($privatePhoto) : null,
            'privatePhotoRefused' => $privatePhoto instanceof Refusal ? $this->refusals->forPerson($privatePhoto, 'readPersonPrivatePhoto') : null,
            'moreFields' => $fields instanceof ProfileFieldList ? self::fieldsOfTheirOwn($fields->items) : [],
            'moreRefused' => $fields instanceof Refusal ? $this->refusals->forPerson($fields, 'listProfileFields') : null,
            'moreValues' => self::values($record),
            'certifications' => $certifications instanceof CertificationHoldingList ? CertificationLines::of($certifications, $this->time->zone(), $this->addresses) : [],
            'certificationsRefused' => $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listPersonCertificationHoldings') : null,
            'affiliations' => $affiliations instanceof AffiliationList ? $affiliations->items : [],
            'affiliationsZone' => $this->time->zone(),
            'affiliationsRefused' => $affiliations instanceof Refusal ? $this->refusals->forPerson($affiliations, 'listPersonAffiliations') : null,
        ])->render());
    }

    /**
     * The parts a press that moves the record's version tag redraws: with the section Email where the person
     * signs in, since its Remove carries the tag, and without it where the page has no such section.
     *
     * @param  Person  $record  Their own record.
     */
    public static function redraws(Person $record): string
    {
        return $record->signInAddress !== null ? self::EMAIL : self::DETAILS;
    }

    /**
     * The fields whose value a person sees of themselves, in the list's order.
     *
     * @param  list<ProfileField>  $fields  The fields in use.
     * @return list<ProfileField>
     */
    private static function fieldsOfTheirOwn(array $fields): array
    {
        return array_values(array_filter($fields, static fn (ProfileField $field): bool => $field->visibility === ProfileFieldVisibility::Profile));
    }

    /**
     * The person's values of the organization's fields on record, by the field's key, each as the API
     * answered it, in its type's form.
     *
     * @param  Person  $record  Their own record.
     * @return array<string, string|int|float|bool|array<array-key, mixed>|\stdClass|null>
     */
    private static function values(Person $record): array
    {
        $values = [];
        foreach ($record->profileFields ?? [] as $value) {
            $values[$value->fieldKey] = $value->value;
        }

        return $values;
    }

    /**
     * The day, in the organization's time zone, of the ID check that accepted the person's legal name, from the
     * checks their record was read with: null where it is not locked, or their checks were not given.
     *
     * @param  Person  $record  The person's own record.
     */
    private function acceptedOn(Person $record): ?string
    {
        if ($record->legalNameLocked !== true) {
            return null;
        }
        $checks = $this->person->included(PersonInclude::IdentityChecks, IdentityCheckList::class);

        return $checks instanceof IdentityCheckList
            ? IdentityDocuments::accepting($record, $checks->items)?->checkedAt->setTimezone($this->time->zone())->format('j M Y')
            : null;
    }

    /**
     * One agreement's line: its title, the day it was signed, the day by which a newer version must be
     * signed, the page that signs the current version where they have not signed it or must again, whether a
     * signature of it is not counted, since it was typed before the email address was confirmed, and each
     * signature, newest first, with its version, its day and the page that shows what it signed. For a
     * person under 18, who has signed its two parts ({@see MinorSignatures}); while only a parent or
     * guardian's part is left, nothing to sign is offered, since the person has signed theirs. One not asked
     * of them any more (`asked`), listed because they signed it, offers nothing to sign and says the day it was
     * signed.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     * @param  string  $name  The person's display name.
     * @return array{title: string, signedOn: ?string, signAgainBy: ?string, sign: ?string, voided: bool, minor: ?string, signatures: list<array{versionNumber: int, day: string, href: string}>}
     */
    private function agreementLine(PersonAgreement $agreement, string $name): array
    {
        if (! $agreement->asked) {
            return [
                'title' => $agreement->title,
                'signedOn' => AgreementDays::lastSignedOn($agreement, $this->time->zone()),
                'signAgainBy' => null,
                'voided' => false,
                'minor' => null,
                'sign' => null,
                'signatures' => $this->signatureLines($agreement),
            ];
        }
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
            'signatures' => $this->signatureLines($agreement),
        ];
    }

    /**
     * Each signature of an agreement, newest first, with its version, its day and the page that shows what it
     * signed.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     * @return list<array{versionNumber: int, day: string, href: string}>
     */
    private function signatureLines(PersonAgreement $agreement): array
    {
        return array_map(fn (AgreementSignature $signature): array => [
            'versionNumber' => $signature->versionNumber,
            'day' => MembershipWords::day($signature->signedAt->setTimezone($this->time->zone())->format('Y-m-d')),
            'href' => $this->urls->route('portal.profile.agreement', ['signatureId' => $signature->id], false),
        ], $agreement->signatures);
    }
}
