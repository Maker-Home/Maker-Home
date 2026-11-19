<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/charges/{chargeId}`: one charge of a person's money (docs/design.md PAY-16, readCharge):
 * whose, how much, what it pays, where it stands and, once settled, the payment it made or why it failed.
 * It is the page an admin waits on after charging a saved card, and reads again until the charge
 * settles; and the page where a charge stuck at the payment company, or one a later report of the
 * payment company contradicts, is settled by hand ({@see ShowSettleCharge}). It makes one call.
 */
final readonly class ShowCharge
{
    /** The parts Settle manually redraws once it is saved (public/assets/parts.js): every part, the head first. */
    public const string HEAD = 'chargeHead chargeActs chargeFacts';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $chargeId  The charge's id, from the path.
     */
    public function __invoke(string $chargeId): Response
    {
        $charge = $this->api->readCharge($chargeId);
        if ($charge instanceof Refusal) {
            return $this->pages->refusedPage($charge, 'readCharge', 'Charge');
        }

        return new Response($this->views->make('admin.money.payments.charge', [
            'charge' => $charge,
            'needsSettling' => $charge->stuck || $charge->reportedOutcome !== null,
            'maySettle' => $this->access->holds(PermissionKey::MoneyChargeSettleByHand),
        ])->render());
    }
}
