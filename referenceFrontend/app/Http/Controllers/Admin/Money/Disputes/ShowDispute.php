<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/disputes/{disputeId}`: one dispute (docs/design.md PAY-11, W-16, readDispute): who disputed
 * it, where it stands, the charge and the payment it is about, every report of it from the payment
 * company with the amount each named, and the notes admins wrote, with Add note, which opens the form that
 * adds one in the modal ({@see ShowAddDisputeNote}), drawn disabled for a person who may not work disputes.
 * Nothing is done to the member: the page says so, and says that a payment whose dispute is open or lost is
 * not refunded here. It leads to the person, whose history and agreements the treasurer reads, and to the
 * payment. It makes one call, and with it, where the page was opened from the list of disputes, the
 * dispute's neighbors there.
 *
 * The dispute has no field of its own, so its page stands under the record head with no Save: its one act,
 * Record a chargeback, stands where Save would. Opened from the list of disputes, whose address its link
 * carries ({@see DisputeList}), it steps through the list (readDisputeNeighbors). Opened from another page of
 * the admin screens, as a payment's, Back alone leads there, its address kept ({@see OpenedFrom}); opened any
 * other way, Back alone leads to the list of disputes.
 */
final readonly class ShowDispute
{
    /** The note's form, as its refusal names it. */
    public const string NOTE_FORM = 'note';

    /** The parts Add note's save redraws (public/assets/parts.js): the notes first, then the head. */
    public const string NOTES = 'disputeNotes disputeHead';

    /** The parts Record a chargeback names: the head. Its save leads on to the payment's page. */
    public const string HEAD = 'disputeHead';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list of disputes, for Back alone.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $disputeId  The dispute's id, from the path.
     */
    public function __invoke(Request $request, string $disputeId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $dispute = $this->pool->readDispute($disputeId)->answer();
        if ($dispute instanceof Refusal) {
            return $this->pages->refusedPage($dispute, 'readDispute', 'Dispute');
        }

        return new Response($this->views->make('admin.money.disputes.show', [
            'dispute' => $dispute,
            // The neighbors are read once the dispute is given, and only where the list of disputes opened it.
            'steps' => $this->stepping->steps($request, DisputeList::ROUTE, DisputeList::OPERATION, $disputeId, 'admin.disputes.show', 'disputeId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(DisputeList::ROUTE), 'Disputes'),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
