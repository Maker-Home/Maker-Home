<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay/paid`: the Paid tab of the treasurer's page of instructor pay (docs/design.md
 * INS-6, listInstructorPayments): the payments recorded, voided ones among them, the latest day paid
 * first, a page at a time by the API's cursor, for one instructor where an instructor's link set the
 * filter (`personId`), as a person's account sets the payer on the Payments list. A row opens its payment
 * in a modal. Void, on a payment that stands, is drawn for a person who may manage instructor pay, and
 * disabled for one who may not.
 */
final readonly class ShowInstructorPayments
{
    /** The query field of the filter by instructor. */
    public const string INSTRUCTOR = 'personId';

    /** The parts a void redraws, and a filter or a page: the list with its filter's line and its pager. */
    public const string PARTS = 'paidList';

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
     *
     * @param  Request  $request  The request, with the filter and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MoneyInstructorPayView, InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $instructor = FormInput::query($request, self::INSTRUCTOR);
        $cursor = FormInput::query($request, 'cursor');
        $listed = $this->api->listInstructorPayments(personId: $instructor, cursor: $cursor);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listInstructorPayments', InstructorPayTabs::TITLE);
        }

        return new Response($this->views->make('admin.instructorPay.paid', [
            'listed' => $listed,
            'instructor' => $instructor,
            'cursor' => $cursor,
            'disabledTabs' => $this->tabs->disabled(),
            'mayManage' => $this->access->holds(PermissionKey::MoneyInstructorPayManage),
        ])->render());
    }
}
