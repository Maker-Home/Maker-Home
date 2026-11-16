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
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /join/purchases/{purchaseId}/agreements/{agreementKey}/versions/{versionNumber}`: one agreement a
 * joining asks, on a page of its own (docs/design.md D243, AGR-2, `readAgreementVersion`): which of the
 * agreements it is, its whole text as plain text, one paragraph a line, and at its foot the name the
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
     * @param  string  $agreementKey  The agreement's key.
     * @param  string  $versionNumber  The version's number.
     *
     * @throws NotFoundHttpException When the purchase asks no such agreement, or the server has no such version.
     */
    public function __invoke(Request $request, string $purchaseId, string $agreementKey, string $versionNumber): Response|RedirectResponse
    {
        $kept = $this->joining->kept($purchaseId);
        $purchase = $kept === null ? null : $this->joining->read($kept);
        if ($kept === null || $purchase === null) {
            return $this->joining->notHere();
        }
        if (! $purchase instanceof Purchase || $purchase->state !== PurchaseState::Open) {
            return new RedirectResponse(JoinSteps::purchasePage($this->urls, $purchaseId), 303);
        }
        $asked = self::asked($purchase, $agreementKey, (int) $versionNumber) ?? throw new NotFoundHttpException;
        if ($asked->signed) {
            return new RedirectResponse(JoinSteps::next($this->urls, $purchase), 303);
        }
        $version = $this->api->readAgreementVersion($agreementKey, $versionNumber);
        $refusal = $version instanceof Refusal ? $this->refusals->forPerson($version, 'readAgreementVersion') : null;
        if ($refusal?->knownCode() === RefusalCode::NotFound) {
            throw new NotFoundHttpException;
        }
        $lines = $version instanceof Refusal ? [] : (preg_split('/\R/u', $version->text) ?: []);
        $position = array_search($asked, $purchase->agreements, true);

        return new Response($this->views->make('public.join.agreement', [
            'title' => $asked->name,
            'step' => is_int($position) && count($purchase->agreements) > 1 ? 'Agreement '.($position + 1).' of '.count($purchase->agreements) : null,
            'paragraphs' => array_values(array_filter(array_map(trim(...), $lines), static fn (string $line): bool => $line !== '')),
            'textRefusal' => $refusal,
            'back' => JoinSteps::purchasePage($this->urls, $purchaseId),
            'action' => $this->urls->route('join.signature', ['purchaseId' => $purchaseId, 'agreementKey' => $agreementKey, 'versionNumber' => $asked->versionNumber], false),
            'faults' => FormFaults::fromSession($this->session),
            'form' => SignJoiningAgreement::FORM,
            'idempotencyKey' => $this->keys->forForm($request, SignJoiningAgreement::FORM),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * The agreement of that key and version the purchase asks of the buyer.
     *
     * @param  Purchase  $purchase  The purchase as read.
     * @param  string  $agreementKey  The agreement's key.
     * @param  int  $versionNumber  The version's number.
     */
    private static function asked(Purchase $purchase, string $agreementKey, int $versionNumber): ?PurchaseAgreement
    {
        foreach ($purchase->agreements as $agreement) {
            if ($agreement->agreementKey === $agreementKey && $agreement->versionNumber === $versionNumber && $agreement->attendee === 0) {
                return $agreement;
            }
        }

        return null;
    }
}
