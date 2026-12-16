<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiPool;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\AgreementDays;
use App\Support\Portal\CertificationLines;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/children/{personId}`: a child's contact details and emergency contact, which their
 * guardian keeps up to date from the guardian's own sign-in (docs/design.md W-87, PRM-15, `readPerson`).
 * The page is offered only for a person the guardian's own record names among their children: anyone
 * else, a household adult the API would let the person read among them, is refused as the API refuses a
 * person not reached, and the API is not asked (SEC-10). The page is the child's form (D317), under the
 * record head with Back alone, to the guardian's own profile, since no list holds it, Save and Discard, and
 * the links to its sections. Its first section, Details, is the form ({@see UpdateChild}): the two names, the
 * email address their messages go to, the phone, the postal address and the emergency contact, with what the
 * old member system keeps drawn disabled (MIG-25) and a locked legal name drawn disabled without the check's
 * day, which a guardian may not read. It carries the values it was drawn with, so a Save sends only where
 * something was typed otherwise. Save and Discard redraw the head, which names the child, and the form in
 * place ({@see self::DETAILS}). The child's agreements and certifications come with their record, as its
 * includes, in the one read.
 *
 * Agreements (AGR-8, the include `agreements`): each agreement the child stands in, with who has signed its
 * two parts and what is still to sign ({@see MinorSignatures}). Where the guardian's part is still to
 * sign, or a newer version asks it again, Sign for {child} opens the agreement's text and the guardian's
 * part in the modal ({@see ShowChildAgreement}), and signing redraws the card ({@see self::AGREEMENTS}). A
 * part already signed says so and offers nothing. Where the read does not offer them, the card says the
 * guardian does not have permission to see them.
 *
 * Certifications (POR-9, the include `certificationHoldings`): the child's, drawn as on the guardian's own
 * profile ({@see CertificationLines}), where the server lets the guardian read them. The server gives a
 * person's certifications to the person and to an adult of their household, so where it does not give them
 * to the guardian, as to a guardian outside the child's household, the card is left out.
 */
final readonly class ShowChild
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'childForm';

    /** The parts Save and Discard redraw: the head with their name, and the part that holds the form. */
    public const string DETAILS = 'childHead childDetails';

    /** The part a signature for the child redraws: the card of their agreements. */
    public const string AGREEMENTS = 'childAgreements';

    /** The card of the child's certifications, a part of the page with nothing to press. */
    public const string CERTIFICATIONS = 'childCertifications';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalResponses  $responses  The page when the child is not theirs or the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  RefusalsForPeople  $refusals  A refusal of the agreements, as the card shows it.
     * @param  UrlGenerator  $urls  The page that signs for the child, a refresher program's page, and the guardian's own profile.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $time  The day a certification was revoked, in the organization's time.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private Session $session,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private Factory $views,
        private OrganizationTime $time,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last press left.
     * @param  string  $personId  The child's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        if (! $this->person->isGuardianOf($personId)) {
            return $this->responses->refusedPage(PortalRefusals::notAChild(), 'readPerson', 'Your child');
        }
        $child = $this->pool->readPerson($personId, PersonInclude::Agreements->value.','.PersonInclude::CertificationHoldings->value)->answer();
        if ($child instanceof Refusal) {
            return $this->responses->refusedPage($child, 'readPerson', 'Your child');
        }

        $agreements = $child->included->agreements ?? self::notIncluded($child, PersonInclude::Agreements);
        $certifications = $child->included?->certificationHoldings;

        $certified = $certifications instanceof CertificationHoldingList;
        $hasAgreements = ! $agreements instanceof PersonAgreementList || $agreements->items !== [];

        return new Response($this->views->make('portal.profile.child', [
            'child' => $child,
            'person' => $child,
            'own' => false,
            'steps' => Steps::backAlone($this->urls->route('portal.profile'), 'your profile'),
            'sections' => ['detailsSection' => 'Details', ...($hasAgreements ? ['agreementsSection' => 'Agreements'] : []), ...($certified ? ['certificationsSection' => 'Certifications'] : []), 'registrationsSection' => 'Registrations'],
            'form' => UpdateChild::FORM,
            'etag' => RecordTags::forForm($request, UpdateChild::FORM, $child->etag),
            'acceptedOn' => null,
            'othersSaved' => null,
            'agreements' => $agreements instanceof PersonAgreementList ? array_map(fn (PersonAgreement $agreement): array => $this->agreementLine($agreement, $child), $agreements->items) : [],
            'agreementsRefused' => match (true) {
                $agreements instanceof Refusal => $this->refusals->forPerson($agreements, 'readPerson'),
                $agreements instanceof ShownRefusal => $agreements,
                default => null,
            },
            'faults' => FormFaults::fromSession($this->session),
            'certifications' => $certified ? CertificationLines::of($certifications, $this->time->zone(), $this->addresses) : null,
        ])->render());
    }

    /**
     * Why the child's agreements were not given beside their record: the server could not read them just
     * then, where the read offered them; and otherwise that the guardian may not see them.
     *
     * @param  Person  $child  The child, as read.
     * @param  PersonInclude  $include  The include.
     */
    private static function notIncluded(Person $child, PersonInclude $include): Refusal|ShownRefusal
    {
        foreach ($child->includable ?? [] as $offered) {
            if ($offered === $include || $offered === $include->value) {
                return PortalRefusals::unreadable();
            }
        }

        return new ShownRefusal(RefusalCode::PermissionMissing->value, sprintf('You do not have permission to see %s\'s agreements.', $child->displayName));
    }

    /**
     * One agreement of the child's: its title, who has signed its two parts, what is still to sign, and the
     * page that signs the guardian's part where it is still to sign or a newer version asks it again. One no
     * longer asked of the child (`asked`), listed because it was signed, says the day it was signed and offers
     * nothing to sign.
     *
     * @param  PersonAgreement  $agreement  Where the child stands in it.
     * @param  Person  $child  The child.
     * @return array{title: string, signedBy: ?string, stillToSign: string, sign: ?string}
     */
    private function agreementLine(PersonAgreement $agreement, Person $child): array
    {
        if (! $agreement->asked) {
            $on = AgreementDays::lastSignedOn($agreement, $this->time->zone());

            return ['title' => $agreement->title, 'signedBy' => null, 'stillToSign' => $on === null ? 'Signed.' : 'Signed on '.$on.'.', 'sign' => null];
        }

        return [
            'title' => $agreement->title,
            'signedBy' => MinorSignatures::sentence($agreement, $child->displayName),
            'stillToSign' => MinorSignatures::stillToSignLine($agreement, $child->displayName),
            'sign' => MinorSignatures::guardianToSign($agreement)
                ? $this->urls->route('portal.profile.child.agreement', ['personId' => $child->id, 'documentId' => $agreement->documentId, 'versionNumber' => $agreement->currentVersionNumber], false)
                : null,
        ];
    }
}
