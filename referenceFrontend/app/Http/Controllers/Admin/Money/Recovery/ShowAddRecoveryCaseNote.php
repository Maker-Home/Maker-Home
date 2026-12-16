<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/recovery-cases/{recoveryCaseId}/note`: the form that adds a note to a case of a failed payment
 * (docs/design.md PAY-26, PAY-35, addRecoveryCaseNote), a form's own page that opens in the modal from Add
 * note on the case's Notes card: the note, for the admins, and whether the admin contacted the payer. A note
 * is a record of its own, attached to the case, so it is added from its card (docs/codingStandards.md,
 * Pages). Its Save is drawn disabled, with the kit's words, for a person who may not add one. It makes one
 * call, the case, to name the payer.
 */
final readonly class ShowAddRecoveryCaseNote
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Whether the person may add a note, so Save is drawn disabled where they may not.
     */
    public function __construct(
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address the case's page was opened from in `from`.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): Response
    {
        $this->access->token();
        $case = $this->pool->readRecoveryCase($recoveryCaseId)->answer();
        if ($case instanceof Refusal) {
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Add a note');
        }

        return new Response($this->views->make('admin.money.recovery.note', [
            'case' => $case,
            'kept' => OpenedFrom::kept($request),
            'mayAdd' => $this->access->mayCall('addRecoveryCaseNote'),
            'key' => $this->keys->forForm($request, ShowRecoveryCase::NOTE_FORM),
        ])->render());
    }
}
