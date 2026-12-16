<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/credit-payouts/new`: the first step of paying out a person's credit
 * (docs/design.md PAY-41, SEC-59, orderCreditPayout): how much of it, how it is paid (cash, a check or a
 * bank transfer) and a note. Nothing is written on this step: the next page names the amount and the
 * person, and the credit is spent only once that is confirmed ({@see ShowPayoutOrder}). It makes two
 * calls, the person and the account, which says what they have in credit. A modal shows it; it is a
 * page of its own with script off.
 */
final readonly class ShowOrderPayout
{
    /** The form's name on its page. */
    public const string FORM = 'payout';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the order carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Pay out credit');
        }
        // The person's account is read once the person is given.
        $account = $this->pool->readAccount($personId)->answer();
        if ($account instanceof Refusal) {
            return $this->pages->refusedPage($account, 'readAccount', 'Pay out credit');
        }

        return new Response($this->views->make('admin.money.accounts.payout', [
            'person' => $person,
            'credit' => $account->inCredit,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
