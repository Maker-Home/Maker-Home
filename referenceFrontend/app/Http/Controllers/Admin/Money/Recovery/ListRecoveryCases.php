<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\BillingWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecoveryWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/recoveryCases`: the payments board (docs/design.md PAY-35, ADM-12, PAY-26,
 * listRecoveryCases): everyone who is behind on anything, membership or service, the oldest first, a page
 * of the API's list at a time. Each row names the payer, leading to their page, what is affected, leading
 * to the case, what is owed, the days overdue from the day it was due, where the case stands, the last
 * message, when its link was last opened, the last contact and the next step. The chips choose a status,
 * open cases by default; the filters choose a type, cases overdue more than some days, whether a contact
 * was logged and whether a hold is in force. An open row offers Log a contact ({@see ShowLogContact})
 * and, where it is not held, Send a reminder ({@see SendRecoveryCaseReminder}), each drawn disabled for a
 * person who may not work cases. What is affected leads to the case for a person who may view cases, and
 * is plain words for anyone else. It makes one call.
 */
final readonly class ListRecoveryCases
{
    /** The most days the overdue filter takes. */
    private const int MOST_DAYS = 3650;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today.
     * @param  IdempotencyKeys  $keys  The key each reminder carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  UrlGenerator  $urls  Each case's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationDays $days,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The form of a case's reminder on the board, as its refusal names it.
     *
     * @param  string  $recoveryCaseId  The case's id.
     */
    public static function reminderForm(string $recoveryCaseId): string
    {
        return 'reminder'.$recoveryCaseId;
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `status`, `type`, `overdue`, `contacted`, `held` and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $status = FormInput::query($request, 'status');
        $status = $status !== null && array_key_exists($status, RecoveryWords::statusChoices()) ? $status : RecoveryWords::OPEN;
        $type = InvoiceLineType::tryFrom((string) FormInput::query($request, 'type'));
        $type = in_array($type, RecoveryWords::TYPES, true) ? $type : null;
        $overdue = FormInput::query($request, 'overdue');
        $overdue = $overdue !== null && preg_match('/^[0-9]{1,4}$/', $overdue) === 1 && (int) $overdue <= self::MOST_DAYS ? (int) $overdue : null;
        $contacted = FormInput::yesOrNo($request, 'contacted');
        $held = FormInput::yesOrNo($request, 'held');
        $cursor = FormInput::query($request, 'cursor');
        $cases = $this->api->listRecoveryCases(
            RecoveryWords::standingsFor($status),
            $type?->value,
            null,
            $overdue !== null ? $this->days->fromToday(-($overdue + 1)) : null,
            $contacted,
            $held,
            $cursor,
        );
        if ($cases instanceof Refusal) {
            return $this->pages->refusedPage($cases, 'listRecoveryCases', 'Payments');
        }
        $keys = [];
        $caseLinks = [];
        $mayView = $this->access->holds(PermissionKey::MoneyRecoveryView);
        foreach ($cases->items as $case) {
            if (BillingWords::caseIsOpen($case->standing) && $case->hold === null) {
                $keys[$case->id] = $this->keys->forForm($request, self::reminderForm($case->id));
            }
            if ($mayView) {
                $caseLinks[$case->id] = $this->urls->route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id]);
            }
        }

        return new Response($this->views->make('admin.money.recovery.index', [
            'cases' => $cases,
            'filters' => array_filter([
                'status' => $status === RecoveryWords::OPEN ? null : $status,
                'type' => $type?->value,
                'overdue' => $overdue !== null ? (string) $overdue : null,
                'contacted' => $contacted === null ? null : ($contacted ? 'yes' : 'no'),
                'held' => $held === null ? null : ($held ? 'yes' : 'no'),
            ], static fn (?string $value): bool => $value !== null),
            'status' => $status,
            'cursor' => $cursor,
            'today' => $this->days->today(),
            'mayWork' => $this->access->holds(PermissionKey::MoneyRecoveryWork),
            'caseLinks' => $caseLinks,
            'reminderKeys' => $keys,
        ])->render());
    }
}
