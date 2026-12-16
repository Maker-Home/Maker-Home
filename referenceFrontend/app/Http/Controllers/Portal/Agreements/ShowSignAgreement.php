<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\AgreementSigner;
use App\ApiClient\ApiPool;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MembershipWords;
use App\Support\Ids;
use App\Support\Portal\AgreementDays;
use App\Support\Portal\MinorSignatures;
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
 * `GET /portal/agreements/{documentId}/versions/{versionNumber}`: the page of its own that signs an
 * agreement, a document that must be signed (docs/design.md AGR-1, AGR-2,
 * AGR-5, CNT-7, `readDocument`, `readDocumentVersion`, `listPersonAgreements`): its title, the whole text of
 * the version the address names, as long as it is, drawn as that version is drawn ({@see VersionBody}),
 * and at its foot the name the person types as they sign it and one button; the signature names that same
 * version. It says that it is signed once and kept on their profile. Where the person is current in it
 * already it says so, with the day, and draws no form; where the document stands at a newer version than
 * the address names, it opens that one. A person current by an earlier version, whom the current one asks
 * to sign again by a day (AGR-3), is drawn the current version's text and form, with the day they signed
 * and the day they must sign by, so that they can sign ahead of it. It comes back to where it was opened
 * from ({@see AgreementReturn}). A person under 18 signs their own part here, and the page says a parent or
 * guardian signs it too (AGR-8, {@see MinorSignatures}); where their own part is signed and only the parent
 * or guardian's is left, it says so and draws no form.
 *
 * A link sent before agreements were documents names a key in place of the document's id, and a key is no
 * id the server knows: an address that names no document the server has, or one that need not be signed,
 * goes to the profile, which lists the person's agreements with anything to sign, with the notice
 * {@see self::MOVED}. A version that is not there is the not-found page; any other refusal, a document or version the person
 * may not view among them, is drawn in the
 * server's words.
 */
final readonly class ShowSignAgreement
{
    /** The title of the page where the API refuses it. */
    public const string PLAIN_TITLE = 'Agreement to sign';

    /** What the profile says where a link names no agreement the server gives. */
    public const string MOVED = 'Agreement link moved';

    /** What a document's id looks like; a link sent before names a key, which never does. */
    public const string DOCUMENT_ID = Ids::REGEX;

    /** What the page of a person under 18 adds. */
    public const string GUARDIAN_TOO = 'A parent or guardian signs this too.';

    /** What it says where their own part is signed and the parent or guardian's is not. */
    public const string OWN_SIGNED = 'You have signed your part. A parent or guardian has not signed yet.';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  The person's agreements, for whether they have signed.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  Whether a refusal is not-found.
     * @param  IdempotencyKeys  $keys  The key of the page's form.
     * @param  OrganizationTime  $time  The day a signature was given, in the organization's time.
     * @param  Session  $session  What the last press left.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The way back, and the form's address.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Session $session,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, which may name the session to come back to.
     * @param  string  $documentId  The agreement's document id; a key, in a link sent before.
     * @param  string  $versionNumber  The version's number.
     *
     * @throws NotFoundHttpException When the server has no such version to give.
     */
    public function __invoke(Request $request, string $documentId, string $versionNumber): Response|RedirectResponse
    {
        $back = AgreementReturn::of($request);
        if (preg_match(self::DOCUMENT_ID, $documentId) !== 1) {
            return $this->moved($request);
        }
        $document = $this->pool->readDocument($documentId)->answer();
        if ($document instanceof Refusal) {
            if ($this->refusals->forPerson($document, 'readDocument')->knownCode() === RefusalCode::NotFound) {
                return $this->moved($request);
            }

            return $this->responses->refusedPage($document, 'readDocument', self::PLAIN_TITLE);
        }
        if ($document->signing === null) {
            return $this->moved($request);
        }
        if ((int) $versionNumber < $document->version) {
            return new RedirectResponse($this->urls->route('portal.agreements.sign', ['documentId' => $documentId, 'versionNumber' => $document->version, ...$back->carried()]), 303);
        }
        $version = $this->pool->readDocumentVersion($documentId, $versionNumber)->answer();
        if ($version instanceof Refusal) {
            if ($this->refusals->forPerson($version, 'readDocumentVersion')->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return $this->responses->refusedPage($version, 'readDocumentVersion', $document->title);
        }
        $standing = $this->standing($documentId);
        $current = $standing !== null && $standing->current;
        $ahead = $current && $standing->signAgainBy !== null;
        $signedOn = $current ? AgreementDays::signedOn($standing, $this->time->zone()) : null;
        $minor = $standing !== null && MinorSignatures::isMinors($standing);

        return new Response($this->views->make('portal.agreements.sign', [
            'title' => $version->title,
            'text' => VersionBody::of($version->body, $version->bodyFormat, VersionFiles::ids($version->files), $version->pdf === null ? null : VersionPdf::of($version->documentId, $version->number, $version->title, $version->pdf, true)),
            'files' => VersionFiles::byId($version->files),
            'address' => VersionFiles::url($version->documentId, $version->number),
            'signedOn' => $ahead ? null : $signedOn,
            'signAhead' => $ahead ? ['signedOn' => $signedOn, 'by' => MembershipWords::day($standing->signAgainBy)] : null,
            'minor' => $minor,
            'ownSigned' => $minor && ! $current && ! MinorSignatures::stillToSign($standing, AgreementSigner::Person),
            'back' => $back->url($this->urls, $this->addresses),
            'backLabel' => $back->label(),
            'carried' => $back->carried(),
            'action' => $this->urls->route('portal.agreements.signature', ['documentId' => $documentId, 'versionNumber' => $version->number]),
            'key' => $this->keys->forForm($request, SignAgreement::FORM),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The profile, with the notice that the link no longer works, for an address that names no agreement
     * the server gives.
     *
     * @param  Request  $request  The request.
     */
    private function moved(Request $request): RedirectResponse
    {
        return $this->outcome->done($request, $this->urls->route('portal.profile'), self::MOVED);
    }

    /**
     * Where the person stands in the agreement, as their list of agreements says; null where it cannot
     * be read or does not name it.
     *
     * @param  string  $documentId  The agreement's document id.
     */
    private function standing(string $documentId): ?PersonAgreement
    {
        $agreements = $this->person->agreements();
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
