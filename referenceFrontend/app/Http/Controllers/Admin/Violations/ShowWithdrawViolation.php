<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/violations/{violationId}/withdraw`: Withdraw, the form that withdraws a violation with a reason
 * (docs/design.md VIO-8, withdrawViolation), opened in a modal from the More of the violation's page and from
 * its row on the person's Violations tab ({@see ViolationModals}), and a page of its own with script off. It
 * reads the violation, whose version tag the form carries.
 */
final readonly class ShowWithdrawViolation
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The page's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, which the title's day is in.
     * @param  IdempotencyKeys  $keys  The key the form sends, kept across a refusal.
     * @param  ViolationModals  $modals  Where the form leads back to.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $time,
        private IdempotencyKeys $keys,
        private ViolationModals $modals,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where it was opened from and what the last sending of the form left.
     * @param  string  $violationId  The violation's id, from the path.
     */
    public function __invoke(Request $request, string $violationId): Response
    {
        $this->access->token();
        $asked = $this->pool->readViolation($violationId);
        $this->time->ask();
        $violation = $asked->answer();
        if ($violation instanceof Refusal) {
            return $this->pages->refusedPage($violation, 'readViolation', 'Withdraw');
        }

        return new Response($this->views->make('admin.violations.withdraw', [
            'violation' => $violation,
            'title' => 'Withdraw '.$violation->violationType->name.', '.$this->time->showDay($violation->occurredAt),
            'carried' => ViolationModals::carried($request),
            'back' => $this->modals->back($request, $violation->id, $violation->personId, true),
            'idempotencyKey' => $this->keys->forForm($request, WithdrawViolation::FORM),
        ])->render());
    }
}
