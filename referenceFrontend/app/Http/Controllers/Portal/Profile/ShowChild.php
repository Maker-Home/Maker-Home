<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\CertificationLines;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/children/{personId}`: a child's contact details and emergency contact, which their
 * guardian keeps up to date from the guardian's own sign-in (docs/design.md W-87, PRM-15, `readPerson`).
 * The page is offered only for a person the guardian's own record names among their children: anyone
 * else, a household adult the API would let the person read among them, is refused as the API refuses a
 * person not reached, and the API is not asked (SEC-10). Edit their details opens in the modal, and saving redraws the page's head,
 * which names the child, and the two cards of details in place ({@see self::DETAILS}).
 *
 * Agreements (AGR-8, `listPersonAgreements`): each agreement the child stands in, with who has signed its
 * two parts and what is still to sign ({@see MinorSignatures}). Where the guardian's part is still to
 * sign, or a newer version asks it again, Sign for {child} opens the agreement's text and the guardian's
 * part in the modal ({@see ShowChildAgreement}), and signing redraws the card ({@see self::AGREEMENTS}). A
 * part already signed says so and offers nothing.
 *
 * Certifications (POR-9, `listPersonCertificationHoldings`): the child's, drawn as on the guardian's own
 * profile ({@see CertificationLines}), where the server lets the guardian read them. The server gives a
 * person's certifications to the person and to an adult of their household, so where it refuses the
 * guardian, as it does a guardian outside the child's household, the card is left out.
 */
final readonly class ShowChild
{
    /** The parts a change of the child's details redraws: the head with their name, the contact details and the emergency contact. */
    public const string DETAILS = 'childHead profileDetails profileContact';

    /** The part a signature for the child redraws: the card of their agreements. */
    public const string AGREEMENTS = 'childAgreements';

    /** The card of the child's certifications, a part of the page with nothing to press. */
    public const string CERTIFICATIONS = 'childCertifications';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalAnswers  $answers  The page when the child is not theirs or the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  RefusalsForPeople  $refusals  A refusal of the agreements, as the card shows it.
     * @param  UrlGenerator  $urls  The page that signs for the child, and a refresher course's page.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $time  The day a certification was revoked, in the organization's time.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
        private OrganizationTime $time,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The child's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        if (! $this->person->isGuardianOf($personId)) {
            return $this->answers->refusedPage(PortalRefusals::notAChild(), 'readPerson', 'Your child');
        }
        $child = $this->api->readPerson($personId);
        if ($child instanceof Refusal) {
            return $this->answers->refusedPage($child, 'readPerson', 'Your child');
        }

        $agreements = $this->api->listPersonAgreements($personId);
        $certifications = $this->api->listPersonCertificationHoldings($personId);

        return new Response($this->views->make('portal.profile.child', [
            'child' => $child,
            'agreements' => $agreements instanceof PersonAgreementList ? array_map(fn (PersonAgreement $agreement): array => $this->agreementLine($agreement, $child), $agreements->items) : [],
            'agreementsRefused' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listPersonAgreements') : null,
            'faults' => FormFaults::fromSession($this->session),
            'certifications' => $certifications instanceof CertificationHoldingList ? CertificationLines::of($certifications, $this->time->zone(), $this->urls) : null,
        ])->render());
    }

    /**
     * One agreement of the child's: its title, who has signed its two parts, what is still to sign, and the
     * page that signs the guardian's part where it is still to sign or a newer version asks it again.
     *
     * @param  PersonAgreement  $agreement  Where the child stands in it.
     * @param  Person  $child  The child.
     * @return array{title: string, signedBy: ?string, stillToSign: string, sign: ?string}
     */
    private function agreementLine(PersonAgreement $agreement, Person $child): array
    {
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
