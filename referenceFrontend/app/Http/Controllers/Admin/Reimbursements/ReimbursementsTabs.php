<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reimbursements;

use App\Services\Admin\CurrentPerson;
use App\Support\Kit\NoPermission;
use Illuminate\Http\Request;

/**
 * The tabs of the treasurer's page Reimbursements (docs/design.md PAY-78): Waiting, To pay and All, each a page
 * of its own, and the operation each one's list is read by. A tab whose permission the person does not hold is
 * drawn disabled and says so (docs/codingStandards.md, Pages). The page opens on Waiting. A request that names a
 * class is also on the page Instructor pay, and the answers' forms go back to the page they were opened from
 * ({@see self::FROM}).
 */
final readonly class ReimbursementsTabs
{
    /** The page's title, which every tab shares. */
    public const string TITLE = 'Reimbursements';

    /** @var array<string, string> Each tab's route, and what it says, in order. */
    public const array TABS = [
        'admin.reimbursements.index' => 'Waiting',
        'admin.reimbursements.toPay' => 'To pay',
        'admin.reimbursements.all' => 'All',
    ];

    /** @var array<string, string> The operation each tab's list is read by, by its route. */
    public const array OPERATIONS = [
        'admin.reimbursements.index' => 'listReimbursementRequests',
        'admin.reimbursements.toPay' => 'listInstructorPaymentsDue',
        'admin.reimbursements.all' => 'listReimbursementRequests',
    ];

    /** The query and form field that says which page a form was opened from, so it goes back there. */
    public const string FROM = 'from';

    /** The value of {@see self::FROM} for a form opened from the page Instructor pay. */
    public const string FROM_INSTRUCTOR_PAY = 'instructorPay';

    /** The value of {@see self::FROM} for Record payment opened from the To pay tab of this page. */
    public const string FROM_REIMBURSEMENTS = 'reimbursements';

    /**
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(private CurrentPerson $access) {}

    /**
     * Whether a form was opened from the page Instructor pay, by its query or its form.
     *
     * @param  Request  $request  The request.
     */
    public static function fromInstructorPay(Request $request): bool
    {
        return $request->input(self::FROM, $request->query(self::FROM)) === self::FROM_INSTRUCTOR_PAY;
    }

    /**
     * Whether Record payment was opened from the To pay tab of this page, by its query or its form.
     *
     * @param  Request  $request  The request.
     */
    public static function fromReimbursements(Request $request): bool
    {
        return $request->input(self::FROM, $request->query(self::FROM)) === self::FROM_REIMBURSEMENTS;
    }

    /**
     * The tabs the person may not open, each with what it says of itself.
     *
     * @return array<string, string>
     */
    public function disabled(): array
    {
        $disabled = [];
        foreach (self::OPERATIONS as $route => $operation) {
            if (! $this->access->mayCall($operation)) {
                $disabled[$route] = NoPermission::WORDS;
            }
        }

        return $disabled;
    }
}
