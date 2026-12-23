<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\AssignItemRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/recurring-items`: give a person an item on the term chosen, charged to the
 * saved card of the person who pays for them or with its first term given without charge, with the reason
 * (SVC-2).
 *
 * Assign, a form that carries no amount shown, calls nothing: the form goes back to its page, which draws the
 * confirm from a fresh preview ({@see ShowAssignItem}); a key last sent for another assignment is replaced,
 * so one key stands for one assignment. Confirm sends the amount it drew ({@see AmountShown}), which the
 * server charges or refuses priceChanged, and that refusal draws the confirm again from a fresh preview. The
 * operation asks a recent reauthentication, whose dialog sends the kept form again with the same key, so a
 * retry gives one holding (API-4).
 */
final readonly class AssignItem
{
    /** The form's name on its page. */
    public const string FORM = 'assignItem';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `itemPriceId`, `withoutCharge`, `reason`, the key, and from
     *                            the confirm the amount it drew.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.items.create', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]);
        $shown = AmountShown::sent(FormInput::filled($request, ShowAssignItem::SHOWN));
        if ($shown === null) {
            // A key last sent for another assignment is not sent for this one.
            $keyFor = FormInput::filled($request, ShowAssignItem::KEY_FOR);
            if ($keyFor !== null && $keyFor !== ShowAssignItem::choice(FormInput::text($request, 'itemPriceId'), FormInput::ticked($request, 'withoutCharge'))) {
                $request->merge([IdempotencyKeys::FIELD => $this->keys->fresh()]);
            }

            return $this->outcome->shownAgain($request, self::FORM, $backTo, $request->except(['_token', ShowAssignItem::KEY_FOR]));
        }
        $free = FormInput::ticked($request, 'withoutCharge');
        $assigned = $this->api->assignItem(new AssignItemRequest(
            $personId,
            FormInput::text($request, 'itemPriceId'),
            $shown,
            $free,
            $free ? FormInput::text($request, 'reason') : Omitted::Field,
        ), FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, self::FORM));
        if ($assigned instanceof Refusal) {
            return $this->outcome->refused($request, $assigned, 'assignItem', self::FORM, $backTo, []);
        }
        $holding = $assigned->recurringItem ?? throw new \LogicException('An assignment answers the recurring item it made.');

        return $this->outcome->done($request, $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]), $assigned->charge !== null ? 'Item assigned and charged' : 'Item assigned');
    }
}
