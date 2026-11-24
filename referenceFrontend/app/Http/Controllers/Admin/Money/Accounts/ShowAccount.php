<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling;
use App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/account`: a person's account, as the admin's money screens see it
 * (docs/design.md PAY-5, PAY-41, readAccount): what they owe, how much of it is overdue and what they
 * have in credit; the way to their invoices and their payments, each list kept to them; raising an
 * invoice for them; and paying out their credit in two steps, the order ({@see ShowOrderPayout}) and its
 * confirmation ({@see ShowPayoutOrder}), with every order made, confirmed, waiting or lapsed
 * (listPersonCreditPayoutOrders), a page at a time. It makes two calls, the person and the account, and
 * a third, the orders, for a person who may pay credit out. For a person who may view cases of a failed
 * payment it lists theirs (listPersonRecoveryCases), a page at a time, each leading to its own page
 * ({@see ShowRecoveryCase}). It leads to their renewals ({@see ShowPayerBilling}), invoices and
 * payments, and offers raising an invoice and paying credit out, each drawn disabled for a person who
 * lacks its permission.
 */
final readonly class ShowAccount
{
    /** The parts the two modals name (public/assets/parts.js): the head first, then the summary. Each save leads on to the page of what it made. */
    public const string HEAD = 'accountHead accountSummary';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  A refused list of orders, as the page shows it.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor of the orders.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Account');
        }
        $account = $this->api->readAccount($personId);
        if ($account instanceof Refusal) {
            return $this->pages->refusedPage($account, 'readAccount', 'Account');
        }
        $mayPayOut = $this->access->holds(PermissionKey::MoneyCreditPayOut);
        $cursor = FormInput::query($request, 'cursor');
        $orders = null;
        if ($mayPayOut) {
            $read = $this->api->listPersonCreditPayoutOrders($personId, $cursor);
            $orders = $read instanceof Refusal ? $this->refusals->forPerson($read, 'listPersonCreditPayoutOrders') : $read;
        }
        $casesCursor = FormInput::query($request, 'casesCursor');
        $cases = null;
        if ($this->access->holds(PermissionKey::MoneyRecoveryCaseView, PermissionKey::MoneyRecoveryCaseMineView)) {
            $read = $this->api->listPersonRecoveryCases($personId, $casesCursor);
            $cases = $read instanceof Refusal ? $this->refusals->forPerson($read, 'listPersonRecoveryCases') : $read;
        }

        return new Response($this->views->make('admin.money.accounts.show', [
            'person' => $person,
            'account' => $account,
            'orders' => $orders,
            'cursor' => $cursor,
            'cases' => $cases,
            'casesCursor' => $casesCursor,
            'inCredit' => $account->inCredit->amount > 0,
            'mayViewBilling' => $this->access->holds(PermissionKey::MoneyBillingRunView),
            'mayPayOut' => $this->access->holds(PermissionKey::MoneyCreditPayOut),
            'mayRaise' => $this->access->holds(PermissionKey::MoneyInvoiceCreate),
            'mayListInvoices' => $this->access->holds(PermissionKey::MoneyInvoiceView),
            'mayListPayments' => $this->access->holds(PermissionKey::MoneyPaymentList),
        ])->render());
    }
}
