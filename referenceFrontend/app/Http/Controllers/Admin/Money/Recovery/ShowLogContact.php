<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/recoveryCases/{recoveryCaseId}/contact`: the form that logs a personal contact with the
 * payer of a case (docs/design.md PAY-26, PAY-35, addRecoveryCaseNote), a form's own page that opens in
 * a modal from the case's page or a row of the payments board. It takes a note of what was said, which
 * is kept as a note that records a contact, and says that the case then leaves the list of payments to
 * recover. With `return=board` the form goes back to the board's Open view. It makes one call, the case,
 * to name the payer.
 */
final readonly class ShowLogContact
{
    /** The form's name on its page. */
    public const string FORM = 'logContact';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  RecoveryCaseList  $board  The board's Open view, the way back from a row of it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private RecoveryCaseList $board,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `return` where the form goes back to the board.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): Response
    {
        $this->access->token();
        $case = $this->pool->readRecoveryCase($recoveryCaseId)->answer();
        if ($case instanceof Refusal) {
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Log a contact');
        }

        return new Response($this->views->make('admin.money.recovery.contact', [
            'case' => $case,
            'toBoard' => FormInput::query($request, CaseForms::RETURN) === CaseForms::BOARD,
            'board' => $this->board->openAddress(),
            'key' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
