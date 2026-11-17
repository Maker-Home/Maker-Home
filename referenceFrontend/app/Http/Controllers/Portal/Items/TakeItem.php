<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Items;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\TakeItemRequest;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ItemWords;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/services/{itemId}/terms/{itemPriceId}/holdings`: take the item on that term
 * (docs/design.md POR-6, SVC-2, W-20, `takeItem`). A free unit is held for the member at once and the
 * days up to their next billing day are charged to their saved card. The charge is carried out by a
 * worker, so the browser goes on to the charge's page, which waits for it and says what came of it; a
 * take priced at nothing orders no charge and goes back to the Items page, which shows it. The form's
 * key is sent once, so a second press takes it once. A refusal, such as no unit free or no saved card,
 * goes back to the page the press was made on, in the API's words.
 */
final readonly class TakeItem
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is taking it.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Take it.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $itemId  The item's id, from the path.
     * @param  string  $itemPriceId  The term's id, from the path.
     */
    public function __invoke(Request $request, string $itemId, string $itemPriceId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.items.take', ['itemId' => $itemId, 'itemPriceId' => $itemPriceId], false);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowTakeItem::FORM, $backTo);
        }
        $taken = $this->api->takeItem($token->personId, new TakeItemRequest($itemPriceId), PaymentForms::keyOf($request, $this->keys));
        if ($taken instanceof Refusal) {
            return $this->outcome->refused($request, $taken, 'takeItem', ShowTakeItem::FORM, $backTo, ['personId' => $token->personId]);
        }
        if ($taken->charge !== null) {
            return new RedirectResponse($this->urls->route('portal.items.charge', ['chargeId' => $taken->charge->id], false), 303);
        }
        $holding = $taken->recurringItem;
        if ($holding === null) {
            return $this->outcome->done($request, $this->urls->route('portal.items', [], false), 'Thank you.');
        }

        return $this->outcome->done($request, $this->urls->route('portal.items', [], false), 'You now have '.$holding->item->name.'.'
            .($holding->unit !== null ? ' Yours is '.ItemWords::unit($holding->unit).'.' : ''));
    }
}
