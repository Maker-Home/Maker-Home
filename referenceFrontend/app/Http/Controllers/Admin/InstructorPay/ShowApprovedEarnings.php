<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\InstructorEarning;
use App\ApiClient\InstructorPaymentDue;
use App\ApiClient\Refusal;
use App\ApiClient\ReimbursementRequestState;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay/approved`: the Approved tab of the treasurer's page of instructor pay
 * (docs/design.md INS-6, listInstructorPaymentsDue): one card for each instructor and currency owed
 * approved lines not paid yet, in the API's order, with those lines and the total the server answers. A person
 * owed reimbursements that name no class alone is left to the To pay tab of the page Reimbursements (PAY-75).
 * The page adds nothing up. Record payment, which opens the payment's form with the lines ticked, is
 * drawn where the server says the total can be paid, for a person who may manage instructor pay, and
 * disabled for one who may not.
 */
final readonly class ShowApprovedEarnings
{
    /** The most approved reimbursement requests read to offer Void on their lines. */
    private const int REQUESTS = 200;

    /** The parts a payment recorded from the tab redraws: the cards. */
    public const string PARTS = 'approvedList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  InstructorPayTabs  $tabs  The tabs the person may not open.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private InstructorPayTabs $tabs,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $unopened = $this->pages->unlessRoleGives('listInstructorPaymentsDue', InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        // The approved reimbursement requests name the lines Void is offered on, read beside what is owed.
        $askedRequests = $this->pool->listReimbursementRequests(onClass: true, state: ReimbursementRequestState::Approved->value, limit: self::REQUESTS);
        $due = $this->pool->listInstructorPaymentsDue()->answer();
        $requests = $askedRequests->answer();
        $voidable = [];
        foreach ($requests instanceof Refusal ? [] : $requests->items as $approved) {
            if ($approved->earning !== null) {
                $voidable[$approved->earning] = $approved->id;
            }
        }
        if ($due instanceof Refusal) {
            return $this->pages->refusedPage($due, 'listInstructorPaymentsDue', InstructorPayTabs::TITLE);
        }

        return new Response($this->views->make('admin.instructorPay.approved', [
            // A person owed reimbursements that name no class alone is paid from the page Reimbursements (PAY-75).
            'due' => array_values(array_filter($due->items, static fn (InstructorPaymentDue $owed): bool => array_any($owed->earnings, static fn (InstructorEarning $line): bool => $line->event !== null))),
            'disabledTabs' => $this->tabs->disabled(),
            'mayRecord' => $this->access->mayCall('recordInstructorPayment'),
            'voidable' => $voidable,
        ])->render());
    }
}
