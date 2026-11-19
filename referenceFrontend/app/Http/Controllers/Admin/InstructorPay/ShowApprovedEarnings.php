<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay/approved`: the Approved tab of the treasurer's page of instructor pay
 * (docs/design.md INS-6, listInstructorPaymentsDue): one card for each instructor and currency owed
 * approved lines not paid yet, in the API's order, with those lines and the total the server answers.
 * The page adds nothing up. Record payment, which opens the payment's form with the lines ticked, is
 * drawn where the server says the total can be paid, for a person who may manage instructor pay, and
 * disabled for one who may not.
 */
final readonly class ShowApprovedEarnings
{
    /** The parts a payment recorded from the tab redraws: the cards. */
    public const string PARTS = 'approvedList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  InstructorPayTabs  $tabs  The tabs the person may not open.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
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
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MoneyInstructorPayView, InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $due = $this->api->listInstructorPaymentsDue();
        if ($due instanceof Refusal) {
            return $this->pages->refusedPage($due, 'listInstructorPaymentsDue', InstructorPayTabs::TITLE);
        }

        return new Response($this->views->make('admin.instructorPay.approved', [
            'due' => $due->items,
            'disabledTabs' => $this->tabs->disabled(),
            'mayManage' => $this->access->holds(PermissionKey::MoneyInstructorPayManage),
        ])->render());
    }
}
