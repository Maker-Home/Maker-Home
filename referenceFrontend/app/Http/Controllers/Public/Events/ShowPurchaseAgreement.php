<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseAgreement;
use App\ApiClient\PurchaseState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /events/{eventId}/purchases/{purchaseId}/agreements/{agreementKey}/versions/{versionNumber}/attendees/{attendee}`:
 * the page of its own that signs an agreement a held purchase asks, the liability waiver among them, for
 * a person who registers without signing in (docs/design.md D243, AGR-2, AGR-8, `readPurchase`,
 * `readAgreementVersion`). The whole text, as plain text, one paragraph a line, and at its foot the name
 * typed as it is signed and one button. The buyer signs for themselves, and for each child as their
 * parent or guardian, so the page says for whom. Where it is signed already it says so and draws no form.
 * It comes back to the event's panel, in the panel's own window over the calendar.
 *
 * Where this browser holds no such purchase, or the purchase is no longer open, it goes back to the
 * event's page, which says how it stands. An agreement the purchase does not ask, and a version that is
 * not there, are the not-found page; any other refusal of the text is drawn in the server's words.
 */
final readonly class ShowPurchaseAgreement
{
    /** The title where the purchase gives the agreement no name. */
    public const string PLAIN_TITLE = 'Agreement to sign';

    /** What the way back says. */
    public const string BACK_LABEL = 'Back to the event';

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key of the page's form.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The way back, and the form's address.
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
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $eventId  The event, from the path.
     * @param  string  $purchaseId  The purchase, from the path.
     * @param  string  $agreementKey  The agreement's key, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     * @param  string  $attendee  Who signs it: 0 the buyer, 1 on each child in the order sent.
     *
     * @throws NotFoundHttpException When the purchase does not ask it, or the server has no such version.
     */
    public function __invoke(Request $request, string $eventId, string $purchaseId, string $agreementKey, string $versionNumber, string $attendee): Response|RedirectResponse
    {
        $back = $this->urls->route('events.event', ['eventId' => $eventId], false);
        $kept = $this->held->find($eventId);
        $secret = $this->held->secretOf($eventId, $purchaseId);
        if ($kept === null || $secret === null) {
            return new RedirectResponse($back, 303);
        }
        $purchase = $this->api->readPurchase($purchaseId, $secret);
        if ($purchase instanceof Refusal || $purchase->state !== PurchaseState::Open) {
            return new RedirectResponse($back, 303);
        }
        $asked = self::asked($purchase, $agreementKey, (int) $versionNumber, (int) $attendee);
        if ($asked === null) {
            throw new NotFoundHttpException;
        }
        $version = $this->api->readAgreementVersion($agreementKey, $versionNumber);
        if ($version instanceof Refusal) {
            $shown = $this->refusals->forPerson($version, 'readAgreementVersion');
            if ($shown->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return $this->page($request, $eventId, $purchaseId, $asked, $kept['children'], [], $back, $shown);
        }
        $lines = preg_split('/\R/u', $version->text) ?: [];
        $paragraphs = array_values(array_filter(array_map(trim(...), $lines), static fn (string $line): bool => $line !== ''));

        return $this->page($request, $eventId, $purchaseId, $asked, $kept['children'], $paragraphs, $back, null);
    }

    /**
     * The agreement the purchase asks, by its key, version and attendee.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  string  $agreementKey  The agreement's key.
     * @param  int  $versionNumber  The version's number.
     * @param  int  $attendee  Who signs it.
     * @return ?PurchaseAgreement Null where it asks no such agreement.
     */
    private static function asked(Purchase $purchase, string $agreementKey, int $versionNumber, int $attendee): ?PurchaseAgreement
    {
        foreach ($purchase->agreements as $agreement) {
            if ($agreement->agreementKey === $agreementKey && $agreement->versionNumber === $versionNumber && $agreement->attendee === $attendee) {
                return $agreement;
            }
        }

        return null;
    }

    /**
     * The page, which keeps nothing.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $eventId  The event.
     * @param  string  $purchaseId  The purchase.
     * @param  PurchaseAgreement  $asked  The agreement asked.
     * @param  int  $children  How many children the purchase registers.
     * @param  list<string>  $paragraphs  The text, one paragraph a line; empty where it could not be read.
     * @param  string  $back  The event's page.
     * @param  ?ShownRefusal  $readRefusal  Why the text could not be read; null where it was.
     */
    private function page(Request $request, string $eventId, string $purchaseId, PurchaseAgreement $asked, int $children, array $paragraphs, string $back, ?ShownRefusal $readRefusal): Response
    {
        return new Response($this->views->make('public.events.purchaseAgreement', [
            'title' => $asked->name !== '' ? $asked->name : self::PLAIN_TITLE,
            'forWhom' => NonmemberSides::forWhom($asked->attendee, $children),
            'forChild' => $asked->attendee > 0,
            'signed' => $asked->signed,
            'paragraphs' => $paragraphs,
            'readRefusal' => $readRefusal,
            'back' => $back,
            'backLabel' => self::BACK_LABEL,
            'organizationName' => $this->organization->name(),
            'action' => $this->urls->route('events.purchaseSignature', [
                'eventId' => $eventId, 'purchaseId' => $purchaseId, 'agreementKey' => $asked->agreementKey,
                'versionNumber' => $asked->versionNumber, 'attendee' => $asked->attendee,
            ]),
            'key' => $this->keys->forForm($request, SignPurchaseAgreement::FORM),
            'faults' => FormFaults::fromSession($this->session),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
