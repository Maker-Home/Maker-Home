<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentVersion;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseAgreement;
use App\ApiClient\PurchaseState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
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
 * `GET /sessions/{sessionId}/purchases/{purchaseId}/agreements/{documentId}/versions/{versionNumber}/attendees/{attendee}`:
 * the page of its own that signs an agreement a held purchase asks, for
 * a person who registers without signing in (docs/design.md D243, AGR-2, AGR-8, `readPurchase`,
 * `readDocumentVersion`). The whole text of the version it asks, drawn as that version is drawn, and at its foot the name
 * typed as it is signed and one button. The buyer signs for themselves, and for each child as their
 * parent or guardian, so the page says for whom. Where it is signed already it says so and draws no form.
 * It comes back to the session's own page, over which it opens in the dialog.
 *
 * Where this browser holds no such purchase, or the purchase is no longer open, it goes back to the
 * session's page, which says how it stands. An agreement the purchase does not ask, and a version that is
 * not there, are the not-found page; any other refusal of the text is drawn in the server's words.
 */
final readonly class ShowPurchaseAgreement
{
    /** The title where the purchase gives the agreement no name. */
    public const string PLAIN_TITLE = 'Agreement to sign';

    /** What the way back says. */
    public const string BACK_LABEL = 'Back to the session';

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key of the page's form.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The way back, and the form's address.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private Session $session,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $sessionId  The session, from the path.
     * @param  string  $purchaseId  The purchase, from the path.
     * @param  string  $documentId  The agreement's document id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     * @param  string  $attendee  Who signs it: 0 the buyer, 1 on each child in the order sent.
     *
     * @throws NotFoundHttpException When the purchase does not ask it, or the server has no such version.
     */
    public function __invoke(Request $request, string $sessionId, string $purchaseId, string $documentId, string $versionNumber, string $attendee): Response|RedirectResponse
    {
        $back = $this->addresses->sessionById($sessionId, false);
        $kept = $this->held->find($sessionId);
        $secret = $this->held->secretOf($sessionId, $purchaseId);
        if ($kept === null || $secret === null) {
            return new RedirectResponse($back, 303);
        }
        $purchase = $this->api->readPurchase($purchaseId, $secret);
        if ($purchase instanceof Refusal || $purchase->state !== PurchaseState::Open) {
            return new RedirectResponse($back, 303);
        }
        $asked = self::asked($purchase, $documentId, (int) $versionNumber, (int) $attendee);
        if ($asked === null) {
            throw new NotFoundHttpException;
        }
        $version = $this->api->readDocumentVersion($documentId, $versionNumber);
        if ($version instanceof Refusal) {
            $shown = $this->refusals->forPerson($version, 'readDocumentVersion');
            if ($shown->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return $this->page($request, $sessionId, $purchaseId, $asked, $purchase->agreements, null, $back, $shown, null);
        }

        return $this->page($request, $sessionId, $purchaseId, $asked, $purchase->agreements, VersionBody::of($version->body, $version->bodyFormat, VersionFiles::ids($version->files), $version->pdf === null ? null : VersionPdf::of($version->documentId, $version->number, $version->title, $version->pdf, true)), $back, null, $version);
    }

    /**
     * The agreement the purchase asks, by its document id, version and attendee.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  string  $documentId  The agreement's document id.
     * @param  int  $versionNumber  The version's number.
     * @param  int  $attendee  Who signs it.
     * @return ?PurchaseAgreement Null where it asks no such agreement.
     */
    private static function asked(Purchase $purchase, string $documentId, int $versionNumber, int $attendee): ?PurchaseAgreement
    {
        foreach ($purchase->agreements as $agreement) {
            if ($agreement->documentId === $documentId && $agreement->versionNumber === $versionNumber && $agreement->attendee === $attendee) {
                return $agreement;
            }
        }

        return null;
    }

    /**
     * The page, which keeps nothing.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $sessionId  The session.
     * @param  string  $purchaseId  The purchase.
     * @param  PurchaseAgreement  $asked  The agreement asked.
     * @param  list<PurchaseAgreement>  $agreements  Every agreement the purchase asks, which place the attendee among them.
     * @param  ?VersionBody  $text  The version's text, drawn as that version is drawn; null where it could not be read.
     * @param  string  $back  The session's page.
     * @param  ?ShownRefusal  $readRefusal  Why the text could not be read; null where it was.
     * @param  ?DocumentVersion  $version  The version, whose files its text draws; null where it could not be read.
     */
    private function page(Request $request, string $sessionId, string $purchaseId, PurchaseAgreement $asked, array $agreements, ?VersionBody $text, string $back, ?ShownRefusal $readRefusal, ?DocumentVersion $version): Response
    {
        return new Response($this->views->make('public.sessions.purchaseAgreement', [
            'title' => $asked->title !== '' ? $asked->title : self::PLAIN_TITLE,
            'forWhom' => NonmemberSides::forWhomAmong($asked->attendee, $agreements),
            'forChild' => $asked->attendee > 0,
            'signed' => $asked->signed,
            'text' => $text,
            'files' => $version === null ? [] : VersionFiles::byId($version->files),
            'address' => $version === null ? null : VersionFiles::url($version->documentId, $version->number),
            'readRefusal' => $readRefusal,
            'back' => $back,
            'backLabel' => self::BACK_LABEL,
            'organizationName' => $this->organization->name(),
            'action' => $this->urls->route('sessions.purchaseSignature', [
                'sessionId' => $sessionId, 'purchaseId' => $purchaseId, 'documentId' => $asked->documentId,
                'versionNumber' => $asked->versionNumber, 'attendee' => $asked->attendee,
            ]),
            'key' => $this->keys->forForm($request, SignPurchaseAgreement::FORM),
            'faults' => FormFaults::fromSession($this->session),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
