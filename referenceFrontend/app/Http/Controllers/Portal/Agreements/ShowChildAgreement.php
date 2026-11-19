<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/profile/children/{personId}/agreements/{agreementKey}/versions/{versionNumber}`: the page
 * on which a parent or guardian signs their part of their child's agreement (docs/design.md AGR-8, W-87,
 * `readAgreementVersion`, `listPersonAgreements`), opened from Sign for {child} on the child's page and
 * from the notice that asks them to sign a new version. The whole text, drawn as plain text, one
 * paragraph a line, and at its foot the guardian's part: the box that says they agree, their full legal
 * name, and Sign. Where the guardian's part is signed already, it says who has signed, in the words of
 * the agreements card ({@see MinorSignatures::sentence()}), and draws no form; where a
 * newer version has taken effect, it opens that one.
 *
 * The page is offered only for a person the guardian's own record names among their children: anyone
 * else is answered as not found, and the API is not asked (SEC-10). A version or an agreement that is not
 * there is the not-found page. The page is one element marked data-mh-modal-body, so the child's page
 * shows it in a modal, and signing redraws that page's card of agreements.
 */
final readonly class ShowChildAgreement
{
    /** The title where the child's agreements could not be read for the agreement's name. */
    public const string PLAIN_TITLE = 'Agreement to sign';

    /** The name's label: the guardian's own. */
    public const string NAME_LABEL = 'Your full legal name (parent or guardian)';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalAnswers  $answers  The page when the child is not theirs or the API refuses.
     * @param  RefusalsForPeople  $refusals  Whether a refusal is not-found.
     * @param  IdempotencyKeys  $keys  The key of the page's form.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The way back, and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, for the key of a form refused.
     * @param  string  $personId  The child's id.
     * @param  string  $agreementKey  The agreement's key.
     * @param  string  $versionNumber  The version's number.
     *
     * @throws NotFoundHttpException When the server has no such version to give.
     */
    public function __invoke(Request $request, string $personId, string $agreementKey, string $versionNumber): Response|RedirectResponse
    {
        $child = self::child($this->person, $personId);
        if ($child === null) {
            return $this->answers->refusedPage(PortalRefusals::notAChild(), 'listPersonAgreements', 'Your child');
        }
        $version = $this->api->readAgreementVersion($agreementKey, $versionNumber);
        if ($version instanceof Refusal) {
            if ($this->refusals->forPerson($version, 'readAgreementVersion')->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return $this->answers->refusedPage($version, 'readAgreementVersion', self::PLAIN_TITLE);
        }
        $standing = $this->standing($personId, $agreementKey);
        if (! $version->current && $standing !== null && $standing->currentVersionNumber !== $version->number) {
            return new RedirectResponse($this->urls->route('portal.profile.child.agreement', ['personId' => $personId, 'agreementKey' => $agreementKey, 'versionNumber' => $standing->currentVersionNumber]), 303);
        }

        return new Response($this->views->make('portal.agreements.child', [
            'title' => $standing->name ?? self::PLAIN_TITLE,
            'childName' => $child->name,
            'paragraphs' => array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $version->text) ?: []), static fn (string $line): bool => $line !== '')),
            'signedBy' => $standing === null ? null : MinorSignatures::sentence($standing, $child->name),
            'signed' => $standing !== null && ! MinorSignatures::guardianToSign($standing),
            'back' => $this->urls->route('portal.profile.child', ['personId' => $personId]),
            'action' => $this->urls->route('portal.profile.child.agreementSignature', ['personId' => $personId, 'agreementKey' => $agreementKey, 'versionNumber' => $version->number]),
            'key' => $this->keys->forForm($request, SignChildAgreement::FORM),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The child, as the guardian's own record names them; null where it names no such child.
     *
     * @param  PortalPerson  $person  The guardian.
     * @param  string  $personId  The child's id.
     */
    public static function child(PortalPerson $person, string $personId): ?PersonSummary
    {
        foreach ($person->children() as $child) {
            if ($child->id === $personId) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Where the child stands in the agreement, as their list of agreements says; null where it cannot be
     * read or does not name it.
     *
     * @param  string  $personId  The child's id.
     * @param  string  $agreementKey  The agreement's key.
     */
    private function standing(string $personId, string $agreementKey): ?PersonAgreement
    {
        $agreements = $this->api->listPersonAgreements($personId);
        if (! $agreements instanceof PersonAgreementList) {
            return null;
        }
        foreach ($agreements->items as $agreement) {
            if ($agreement->agreementKey === $agreementKey) {
                return $agreement;
            }
        }

        return null;
    }
}
