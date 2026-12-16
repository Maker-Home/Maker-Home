<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SwitchRecurringItemBillerRequest;
use App\ApiClient\SwitchRecurringItemBillerRequestBilledBy;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/billing-switch/recurring-items/{recurringItemId}/biller`: switch one holding of storage the
 * store bills to billing here (docs/design.md MIG-28, switchRecurringItemBiller), from its row's "are you
 * sure" on the Storage billed at the store tab, with the day the store is paid through now (`paidThrough`)
 * sent as typed, the form's own idempotency key ({@see IdempotencyKeys}) and the holding's version tag as its
 * row gave it, sent back as it came ({@see RecordTags}). Whether the day is taken is
 * the server's alone. Back to the tab, on the page it was pressed on, with what was done; a refusal goes
 * back to it with the row's box open, the server's words in it and the day put back, and a
 * reauthentication the server asks for opens the dialog that confirms it is you.
 */
final readonly class SwitchStorageBiller
{
    /** The name under which a switch keeps, for the list it redraws, what is still to be done at the store. */
    public const string SWITCHED = 'storageSwitched';

    /** The form's field of the day the store is paid through now. */
    public const string PAID_THROUGH = 'paidThrough';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The tab's address.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * The name of a row's form on the page, as its refusal names it.
     *
     * @param  string  $recurringItemId  The row's holding.
     */
    public static function form(string $recurringItemId): string
    {
        return 'storage-'.$recurringItemId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `paidThrough`, the idempotency key and the holding's tag.
     * @param  string  $recurringItemId  The holding's id, from the path.
     */
    public function __invoke(Request $request, string $recurringItemId): RedirectResponse
    {
        $tab = $this->urls->route('admin.billingSwitch.storage');
        $backTo = MoneyForms::backToList($request, $tab) ?? $tab;
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'switchRecurringItemBiller', self::form($recurringItemId), $backTo);
        }
        $result = $this->api->switchRecurringItemBiller(
            $recurringItemId,
            new SwitchRecurringItemBillerRequest(SwitchRecurringItemBillerRequestBilledBy::Here, trim(FormInput::text($request, self::PAID_THROUGH))),
            $etag,
            FormInput::filled($request, IdempotencyKeys::FIELD),
        );
        if ($result instanceof Refusal) {
            return $this->outcome->refused($request, $result, 'switchRecurringItemBiller', self::form($recurringItemId), $backTo, ['recurringItemId' => $recurringItemId]);
        }

        $this->outcome->keep(self::SWITCHED, ['words' => "{$result->holder->name}'s {$result->item->name} is billed here now. Stop its charge at the store."]);

        return $this->outcome->shown($request, $backTo, ListStorageAtTheStore::ROWS);
    }
}
