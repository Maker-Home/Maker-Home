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
 * `GET /admin/recovery-cases/{recoveryCaseId}/close`: the form that closes a case of a failed payment with
 * a reason (docs/design.md PAY-22, R647, closeRecoveryCase), a form's own page that opens in a modal. It
 * says what closing does: the messages stop and no retry follows, and what is owed stays owed. It makes
 * one call, the case, to name the payer and the amount.
 */
final readonly class ShowCloseRecoveryCase
{
    /** The form's name on its page. */
    public const string FORM = 'closeRecoveryCase';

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
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Close the case');
        }

        return new Response($this->views->make('admin.money.recovery.close', ['case' => $case])->render());
    }
}
