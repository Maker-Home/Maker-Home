<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\BillingWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/recoveryCases/{recoveryCaseId}`: one case of a failed payment (docs/design.md PAY-21 to
 * PAY-26, R647, readRecoveryCase): the payer, what it is for, what it still owes, the days since it
 * opened, why the charge failed, where it stands, whether its messages are held, the retries done, each a
 * charge with where it stands and why it failed, and the next one to come, and each invoice line it is
 * about. An open case offers Close, its form in a modal ({@see ShowCloseRecoveryCase}), to a person who
 * may work cases. What was sent to the payer and whether the case's link was opened are not given by the
 * API, and the page says so. It makes one call.
 */
final readonly class ShowRecoveryCase
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Now.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationDays $days,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(string $recoveryCaseId): Response
    {
        $case = $this->api->readRecoveryCase($recoveryCaseId);
        if ($case instanceof Refusal) {
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Recovery case');
        }

        return new Response($this->views->make('admin.money.recovery.show', [
            'case' => $case,
            'daysOpen' => BillingWords::daysSince($case->openedAt, $this->days->now()),
            'mayClose' => BillingWords::caseIsOpen($case->standing) && $this->access->holds(PermissionKey::MoneyRecoveryWork),
        ])->render());
    }
}
