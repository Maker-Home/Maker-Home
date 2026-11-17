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
use App\Support\Admin\ItemWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/recurringItems`: give the person the path names an item (docs/design.md
 * SVC-2, assignItem), on the term chosen, charged to the saved card of the person who pays for them or
 * with its first term given without charge, with the reason. The API asks for a recent reauthentication, so
 * the first answer may draw the dialog that confirms it is you over the page, and its one answer sends
 * the kept form again. The form carries the idempotency key its page drew, and the sending after the
 * reauthentication carries the same, so a second press and a retry after an unsure answer each give one
 * holding (API-4). Back to the person's page, which shows the recurring item and its unit.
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
     * @param  Request  $request  The form, with `itemPriceId`, `withoutCharge`, `reason` and the key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.items.create', ['personId' => $personId]);
        $free = FormInput::ticked($request, 'withoutCharge');
        $assigned = $this->api->assignItem(new AssignItemRequest(
            $personId,
            FormInput::text($request, 'itemPriceId'),
            $free,
            $free ? FormInput::text($request, 'reason') : Omitted::Field,
        ), FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, self::FORM));
        if ($assigned instanceof Refusal) {
            return $this->outcome->refused($request, $assigned, 'assignItem', self::FORM, $backTo, []);
        }
        $holding = $assigned->recurringItem ?? throw new \LogicException('An assignment answers the recurring item it made.');
        $done = $holding->item->name.' was assigned to '.$holding->holder->name.'.'
            .($holding->unit !== null ? ' Their unit is '.ItemWords::unit($holding->unit).'.' : '')
            .($assigned->charge !== null ? ' The saved card of the person who pays for them is being charged.' : '');

        return $this->outcome->done($request, $this->urls->route('admin.people.show', ['personId' => $personId]), $done);
    }
}
