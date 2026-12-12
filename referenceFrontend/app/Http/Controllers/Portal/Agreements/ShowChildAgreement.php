<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\PersonReference;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\VersionBody;
use App\Support\Portal\VersionFiles;
use App\Support\Portal\VersionPdf;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/profile/children/{personId}/agreements/{documentId}/versions/{versionNumber}`: the page
 * on which a parent or guardian signs their part of their child's agreement (docs/design.md AGR-1, AGR-8,
 * W-87, CNT-7, `readDocument`, `readDocumentVersion`, `listPersonAgreements`), opened from Sign for {child}
 * on the child's page, from the notice that asks them to sign a new version, and from Still to sign on the
 * child's registrations. It comes back to where it was opened from ({@see ChildAgreementReturn}): the
 * child's registrations where its address names them, and the child's page otherwise. The title and the whole
 * text of the version the address names, drawn as that version is drawn ({@see VersionBody}), and at its
 * foot the guardian's part: the box that says they agree, their full legal
 * name, and Sign. Where the guardian's part is signed already, it says who has signed, in the words of
 * the agreements card ({@see MinorSignatures::sentence()}), and draws no form; where a
 * newer version has taken effect, it opens that one.
 *
 * The page is offered only for a person the guardian's own record names among their children: anyone
 * else is refused as the API refuses a person not reached, and the API is not asked (SEC-10). A link sent before agreements were
 * documents names a key in place of the document's id: an address that names no document the server
 * has, or one that need not be signed, goes to the child's page, which lists their agreements, with
 * the notice {@see ShowSignAgreement::MOVED}. A version that is not there is the not-found page; any other refusal, a document or version the person
 * may not view among them, is drawn in the server's words. The page is one element marked data-mh-modal-body, so the child's page
 * shows it in a modal, and signing redraws that page's card of agreements.
 */
final readonly class ShowChildAgreement
{
    /** The title of the page where the API refuses it. */
    public const string PLAIN_TITLE = 'Agreement to sign';

    /** The name's label: the guardian's own. */
    public const string NAME_LABEL = 'Your full legal name (parent or guardian)';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalResponses  $responses  The page when the child is not theirs or the API refuses.
     * @param  RefusalsForPeople  $refusals  Whether a refusal is not-found.
     * @param  IdempotencyKeys  $keys  The key of the page's form.
     * @param  Session  $session  What the last press left.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The way back, and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, for the key of a form refused, which may name the child's registrations to come back to.
     * @param  string  $personId  The child's id.
     * @param  string  $documentId  The agreement's document id; a key, in a link sent before.
     * @param  string  $versionNumber  The version's number.
     *
     * @throws NotFoundHttpException When the server has no such version to give.
     */
    public function __invoke(Request $request, string $personId, string $documentId, string $versionNumber): Response|RedirectResponse
    {
        $child = self::child($this->person, $personId);
        if ($child === null) {
            return $this->responses->refusedPage(PortalRefusals::notAChild(), 'listPersonAgreements', 'Your child');
        }
        $back = ChildAgreementReturn::of($request);
        if (preg_match(ShowSignAgreement::DOCUMENT_ID, $documentId) !== 1) {
            return $this->moved($request, $personId);
        }
        $document = $this->pool->readDocument($documentId)->answer();
        if ($document instanceof Refusal) {
            if ($this->refusals->forPerson($document, 'readDocument')->knownCode() === RefusalCode::NotFound) {
                return $this->moved($request, $personId);
            }

            return $this->responses->refusedPage($document, 'readDocument', self::PLAIN_TITLE);
        }
        if ($document->signing === null) {
            return $this->moved($request, $personId);
        }
        if ((int) $versionNumber < $document->version) {
            return new RedirectResponse($this->urls->route('portal.profile.child.agreement', ['personId' => $personId, 'documentId' => $documentId, 'versionNumber' => $document->version, ...$back->carried()]), 303);
        }
        $version = $this->pool->readDocumentVersion($documentId, $versionNumber)->answer();
        if ($version instanceof Refusal) {
            if ($this->refusals->forPerson($version, 'readDocumentVersion')->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return $this->responses->refusedPage($version, 'readDocumentVersion', $document->title);
        }
        $standing = $this->standing($personId, $documentId);

        return new Response($this->views->make('portal.agreements.child', [
            'title' => $version->title,
            'childName' => $child->name,
            'text' => VersionBody::of($version->body, $version->bodyFormat, VersionFiles::ids($version->files), $version->pdf === null ? null : VersionPdf::of($version->documentId, $version->number, $version->title, $version->pdf, true)),
            'files' => VersionFiles::byId($version->files),
            'address' => VersionFiles::url($version->documentId, $version->number),
            'signedBy' => $standing === null ? null : MinorSignatures::sentence($standing, $child->name),
            'signed' => $standing !== null && ! MinorSignatures::guardianToSign($standing),
            'back' => $back->url($this->urls, $personId),
            'backLabel' => $back->label($child->name),
            'carried' => $back->carried(),
            'action' => $this->urls->route('portal.profile.child.agreementSignature', ['personId' => $personId, 'documentId' => $documentId, 'versionNumber' => $version->number]),
            'key' => $this->keys->forForm($request, SignChildAgreement::FORM),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The child's page, with the notice that the link no longer works, for an address that names no
     * agreement the server gives.
     *
     * @param  Request  $request  The request.
     * @param  string  $personId  The child's id.
     */
    private function moved(Request $request, string $personId): RedirectResponse
    {
        return $this->outcome->done($request, $this->urls->route('portal.profile.child', ['personId' => $personId]), ShowSignAgreement::MOVED);
    }

    /**
     * The child, as the guardian's own record names them; null where it names no such child.
     *
     * @param  PortalPerson  $person  The guardian.
     * @param  string  $personId  The child's id.
     */
    public static function child(PortalPerson $person, string $personId): ?PersonReference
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
     * @param  string  $documentId  The agreement's document id.
     */
    private function standing(string $personId, string $documentId): ?PersonAgreement
    {
        $agreements = $this->pool->listPersonAgreements($personId)->answer();
        if (! $agreements instanceof PersonAgreementList) {
            return null;
        }
        foreach ($agreements->items as $agreement) {
            if ($agreement->documentId === $documentId) {
                return $agreement;
            }
        }

        return null;
    }
}
