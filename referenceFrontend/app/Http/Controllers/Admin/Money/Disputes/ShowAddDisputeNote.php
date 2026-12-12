<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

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
 * `GET /admin/disputes/{disputeId}/note`: the form that adds a note to a dispute (docs/design.md PAY-11, W-16
 * step 2, addDisputeNote), a form's own page that opens in the modal from Add note on the dispute's Notes
 * card: what was sent to the payment company, or what the payer said. A note is a record of its own, attached
 * to the dispute, so it is added from its card (docs/codingStandards.md, Pages). It makes one call, the
 * dispute, to name the payer.
 */
final readonly class ShowAddDisputeNote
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
     * @param  Request  $request  The request, with the address the dispute's page was opened from in `from`.
     * @param  string  $disputeId  The dispute's id, from the path.
     */
    public function __invoke(Request $request, string $disputeId): Response
    {
        $this->access->token();
        $dispute = $this->pool->readDispute($disputeId)->answer();
        if ($dispute instanceof Refusal) {
            return $this->pages->refusedPage($dispute, 'readDispute', 'Add a note');
        }

        return new Response($this->views->make('admin.money.disputes.note', [
            'dispute' => $dispute,
            'kept' => OpenedFrom::kept($request),
            'mayAdd' => $this->access->mayCall('addDisputeNote'),
            'key' => $this->keys->forForm($request, ShowDispute::NOTE_FORM),
        ])->render());
    }
}
