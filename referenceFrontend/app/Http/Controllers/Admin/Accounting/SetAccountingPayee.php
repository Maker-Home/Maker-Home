<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Accounting;

use App\ApiClient\AccountingPayeeType;
use App\ApiClient\ApiClient;
use App\ApiClient\CreateAccountingPayeeRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/accounting-payees`: Save of Set vendor or Set customer
 * ({@see ShowSetAccountingPayee}; docs/design.md QBO-4, W-150), by `createAccountingPayee`, with the form's
 * idempotency key, the type and the pick, its id and name in the books as the picker holds them. The server
 * keeps it at the accounting plugin in place of any kept before, and every later posting refers to it; the
 * treasurer then presses Retry on the posting that waited. Nothing picked is marked and nothing is sent. The
 * API asks a recent reauthentication, so the dialog may be drawn over the form's page; a refusal goes back to
 * the form in the API's words. Saved, it goes back to the list it was opened from, as its address carries it
 * ({@see OpenedFrom}), the page Accounting postings where none is given, whose list is drawn again
 * (`postingsList`, {@see ListAccountingPostings::LIST}).
 */
final readonly class SetAccountingPayee
{
    /** The form's name, as its refusal names it. */
    public const string FORM = 'setAccountingPayee';

    /** The field of the type, vendor or customer. */
    public const string TYPE = 'type';

    /** The field of the pick's id in the books, as the picker holds it. */
    public const string REFERENCE = 'reference';

    /** The field of the pick's name, as the picker shows it. */
    public const string NAME = 'name';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     * @param  UrlGenerator  $urls  The form and the list.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private MoneyForms $forms,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $type = AccountingPayeeType::tryFrom(FormInput::text($request, self::TYPE)) ?? AccountingPayeeType::Vendor;
        $backTo = $this->urls->route('admin.people.accountingPayees.new', ['personId' => $personId, 'type' => $type->value, ...OpenedFrom::kept($request)]);
        $reference = FormInput::text($request, self::REFERENCE);
        if ($reference === '') {
            return $this->forms->notSent($request, self::FORM, $backTo, [self::REFERENCE => 'Pick one from the list.']);
        }
        $name = trim(FormInput::text($request, self::NAME));
        $set = $this->api->createAccountingPayee($personId, new CreateAccountingPayeeRequest($type, $reference, $name === '' ? $reference : $name), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'createAccountingPayee', self::FORM, $backTo, ['personId' => $personId]);
        }

        return $this->outcome->shown($request, OpenedFrom::afterGone($request, $this->urls->route('admin.accountingPostings.index')), 'postingsList');
    }
}
