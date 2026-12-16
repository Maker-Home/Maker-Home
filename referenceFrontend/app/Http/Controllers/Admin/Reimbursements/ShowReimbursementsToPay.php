<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reimbursements;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonEarning;
use App\ApiClient\PersonEarningType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/reimbursements/to-pay`: the To pay tab of the treasurer's page Reimbursements (docs/design.md
 * PAY-75, PAY-78, INS-6, listPersonPaymentsDue): one card for each person and currency owed approved
 * reimbursement lines not paid yet, in the API's order, with those lines alone, each ticked to start with, and
 * Record payment, the person payment of the lines ticked. A person who teaches nothing is paid the
 * same way. Where every line the person is owed is a reimbursement, the card gives the server's total; where they
 * are owed pay beside it, the page adds nothing up and says the payment is the total of the lines ticked. Record
 * payment is drawn where the server says the total can be paid, for a person who may record a payment, and
 * disabled for one who may not.
 */
final readonly class ShowReimbursementsToPay
{
    /** The parts a payment recorded from the tab redraws: the cards. */
    public const string PARTS = 'toPayList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  ReimbursementsTabs  $tabs  The tabs the person may not open.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private ReimbursementsTabs $tabs,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $unopened = $this->pages->unlessRoleGrants('listPersonPaymentsDue', ReimbursementsTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $due = $this->pool->listPersonPaymentsDue()->answer();
        if ($due instanceof Refusal) {
            return $this->pages->refusedPage($due, 'listPersonPaymentsDue', ReimbursementsTabs::TITLE);
        }
        $cards = [];
        foreach ($due->items as $owed) {
            $lines = array_values(array_filter($owed->earnings, static fn (PersonEarning $line): bool => $line->type === PersonEarningType::Reimbursement));
            if ($lines !== []) {
                $cards[] = ['owed' => $owed, 'lines' => $lines, 'alone' => count($lines) === count($owed->earnings)];
            }
        }

        return new Response($this->views->make('admin.reimbursements.toPay', [
            'cards' => $cards,
            'disabledTabs' => $this->tabs->disabled(),
            'mayRecord' => $this->access->mayCall('recordPersonPayment'),
        ])->render());
    }
}
