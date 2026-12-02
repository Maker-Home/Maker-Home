<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseAgreement;
use App\ApiClient\PurchaseState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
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
 * `GET /join/purchases/{purchaseId}/agreements/{documentId}/versions/{versionNumber}`: one agreement a
 * joining asks, on a page of its own (docs/design.md D243, AGR-1, AGR-2, `readDocumentVersion`): which of
 * the agreements it is, the whole text of the version it asks, drawn as that version is drawn
 * ({@see VersionBody}), and at its foot the name the
 * person types as they sign it and one button. It is never signed by a tick. One already signed sends the
 * browser on to the next step, and a purchase no longer open to its own page, which says why. An
 * agreement the purchase does not ask, or a version the server does not have, is the not-found page.
 */
final readonly class ShowJoiningAgreement
{
    /**
     * @param  ApiClient  $api  The API, for the agreement's text.
     * @param  JoiningPurchase  $joining  The purchase, read with its secret.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The pages.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  string  $purchaseId  The purchase's id.
     * @param  string  $documentId  The agreement's document id.
     * @param  string  $versionNumber  The version's number.
     *
     * @throws NotFoundHttpException When the purchase asks no such agreement, or the server has no such version or refuses it.
     */
    public function __invoke(Request $request, string $purchaseId, string $documentId, string $versionNumber): Response|RedirectResponse
    {
        $kept = $this->joining->kept($purchaseId);
        $purchase = $kept === null ? null : $this->joining->read($kept);
        if ($kept === null || $purchase === null) {
            return $this->joining->notHere();
        }
        if (! $purchase instanceof Purchase || $purchase->state !== PurchaseState::Open) {
            return new RedirectResponse(JoinSteps::purchasePage($this->urls, $purchaseId), 303);
        }
        $asked = self::asked($purchase, $documentId, (int) $versionNumber) ?? throw new NotFoundHttpException;
        if ($asked->signed) {
            return new RedirectResponse(JoinSteps::next($this->urls, $purchase), 303);
        }
        $version = $this->api->readDocumentVersion($documentId, $versionNumber);
        $refusal = $version instanceof Refusal ? $this->refusals->forPerson($version, 'readDocumentVersion') : null;
        if (in_array($refusal?->knownCode(), [RefusalCode::NotFound, RefusalCode::PermissionMissing], true)) {
            throw new NotFoundHttpException;
        }

        $position = array_search($asked, $purchase->agreements, true);

        return new Response($this->views->make('public.join.agreement', [
            'title' => $asked->title,
            'step' => is_int($position) && count($purchase->agreements) > 1 ? 'Agreement '.($position + 1).' of '.count($purchase->agreements) : null,
            'text' => $version instanceof Refusal ? null : VersionBody::of($version->body, $version->bodyFormat, VersionFiles::ids($version->files), $version->pdf === null ? null : VersionPdf::of($version->documentId, $version->number, $version->title, $version->pdf, true)),
            'files' => $version instanceof Refusal ? [] : VersionFiles::byId($version->files),
            'address' => $version instanceof Refusal ? null : VersionFiles::address($version->documentId, $version->number),
            'textRefusal' => $refusal,
            'back' => JoinSteps::purchasePage($this->urls, $purchaseId),
            'action' => $this->urls->route('join.signature', ['purchaseId' => $purchaseId, 'documentId' => $documentId, 'versionNumber' => $asked->versionNumber], false),
            'faults' => FormFaults::fromSession($this->session),
            'form' => SignJoiningAgreement::FORM,
            'idempotencyKey' => $this->keys->forForm($request, SignJoiningAgreement::FORM),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * The agreement of that document and version the purchase asks of the buyer.
     *
     * @param  Purchase  $purchase  The purchase as read.
     * @param  string  $documentId  The agreement's document id.
     * @param  int  $versionNumber  The version's number.
     */
    private static function asked(Purchase $purchase, string $documentId, int $versionNumber): ?PurchaseAgreement
    {
        foreach ($purchase->agreements as $agreement) {
            if ($agreement->documentId === $documentId && $agreement->versionNumber === $versionNumber && $agreement->attendee === 0) {
                return $agreement;
            }
        }

        return null;
    }
}
