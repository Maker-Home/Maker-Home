<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/recovery-cases/{recoveryCaseId}/hold`: the form that holds a case of a failed payment
 * (docs/design.md PAY-26, holdRecoveryCase), for a hardship or for a promise to pay by a day, a form's
 * own page that opens in a modal. It says what a hold does: no message is sent and no retry made while
 * it is in force, and a hold with a day ends after that day, when the messages start again. It makes one
 * call, the case, to name the payer.
 */
final readonly class ShowHoldRecoveryCase
{
    /** The form's name on its page. */
    public const string FORM = 'holdCase';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(string $recoveryCaseId): Response
    {
        $this->access->token();
        $case = $this->pool->readRecoveryCase($recoveryCaseId)->answer();
        if ($case instanceof Refusal) {
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Hold the case');
        }

        return new Response($this->views->make('admin.money.recovery.hold', ['case' => $case])->render());
    }
}
