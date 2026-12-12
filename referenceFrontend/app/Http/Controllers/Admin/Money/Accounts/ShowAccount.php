<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\Relationships;
use Illuminate\Contracts\Routing\UrlGenerator;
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
 * ({@see ShowRecoveryCase}). It leads to the Billing section of their page ({@see PayerBillingReader}), invoices and
 * payments, and offers raising an invoice and paying credit out, each drawn disabled for a person who
 * lacks its permission.
 *
 * The account has no field of its own, so its page stands under the record head with no Save: Pay out
 * credit, its one main act, stands where Save would while they have some, and Create an invoice in More. A
 * person has one account and no list holds accounts, so Back alone leads to the person's page, by their
 * name. Each row of the orders carries the account's address, its page of orders kept, as the list's
 * ({@see PayoutOrderList}), so an order's page steps through the person's orders.
 */
final readonly class ShowAccount
{
    /** The parts the two modals name (public/assets/parts.js): the head first, then the summary. Each save leads on to the page of what it made. */
    public const string HEAD = 'accountHead accountSummary';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  A refused list of orders, as the page shows it.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The person's page, for Back, and the account's own address, for the rows.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private AdminResponses $pages,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor of the orders.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Account');
        }
        // The person's account is read once the person is given.
        $account = $this->pool->readAccount($personId)->answer();
        if ($account instanceof Refusal) {
            return $this->pages->refusedPage($account, 'readAccount', 'Account');
        }
        $relationships = Relationships::toPerson($person, $this->access);
        $cursor = FormInput::query($request, 'cursor');
        $casesCursor = FormInput::query($request, 'casesCursor');
        // Once the person is given, the lists their relationship to the caller opens, together.
        $askedOrders = $this->access->mayCallAs('listPersonCreditPayoutOrders', $relationships)
            ? $this->pool->listPersonCreditPayoutOrders($personId, $cursor, returnTotalSize: true) : null;
        $askedCases = $this->access->mayCallAs('listPersonRecoveryCases', $relationships)
            ? $this->pool->listPersonRecoveryCases($personId, $casesCursor, returnTotalSize: true) : null;
        $orders = null;
        if ($askedOrders !== null) {
            $read = $askedOrders->answer();
            $orders = $read instanceof Refusal ? $this->refusals->forPerson($read, 'listPersonCreditPayoutOrders') : $read;
        }
        $cases = null;
        if ($askedCases !== null) {
            $read = $askedCases->answer();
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
            'relationships' => $relationships,
            'steps' => Steps::backAlone($this->urls->route('admin.people.show', ['personId' => $person->id]), $person->displayName),
            'payoutFrom' => [ListAddress::FIELD => $this->urls->route(PayoutOrderList::ROUTE, array_filter(['personId' => $person->id, 'cursor' => $cursor], static fn (?string $value): bool => $value !== null), false)],
        ])->render());
    }
}
