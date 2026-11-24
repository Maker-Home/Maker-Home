<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/disputes/{disputeId}`: one dispute (docs/design.md PAY-11, W-16, readDispute): who disputed
 * it, where it stands, the charge and the payment it is about, every report of it from the payment
 * company with the amount each named, and the notes admins wrote, with the form that adds one
 * ({@see AddDisputeNote}), drawn disabled for a person who may not work disputes. Nothing is done to the
 * member: the page says so, and says that a payment whose dispute is open or lost is not refunded here. It leads to the
 * person, whose history and agreements the treasurer reads, and to the payment. It makes one call.
 */
final readonly class ShowDispute
{
    /** The note's form on the page, as its refusal names it. */
    public const string NOTE_FORM = 'note';

    /** The parts the note's form redraws (public/assets/parts.js): the notes, with the form. */
    public const string NOTES = 'disputeNotes';

    /** The parts Record a chargeback names: the head. Its save leads on to the payment's page. */
    public const string HEAD = 'disputeHead';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  IdempotencyKeys  $keys  The key the note carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $disputeId  The dispute's id, from the path.
     */
    public function __invoke(Request $request, string $disputeId): Response
    {
        $dispute = $this->api->readDispute($disputeId);
        if ($dispute instanceof Refusal) {
            return $this->pages->refusedPage($dispute, 'readDispute', 'Dispute');
        }

        return new Response($this->views->make('admin.money.disputes.show', [
            'dispute' => $dispute,
            'mayNote' => $this->access->holds(PermissionKey::MoneyDisputeEdit),
            'mayRecordRefund' => $this->access->holds(PermissionKey::MoneyPaymentRefund),
            'noteKey' => $this->keys->forForm($request, self::NOTE_FORM),
        ])->render());
    }
}
