<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/charges/{chargeId}/settle`: the form that settles a stuck charge by hand (docs/design.md
 * PAY-16, settleChargeByHand): the admin, having looked at the payment company's own records, states
 * that it was taken, with the company's id for the charge and the day, or that nothing was taken. Its
 * title names the amount and the person. The API asks a reauthentication each time. It makes one call,
 * the charge. A modal shows it; it is a page of its own with script off.
 */
final readonly class ShowSettleCharge
{
    /** The form's name on its page. */
    public const string FORM = 'settleCharge';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $chargeId  The charge's id, from the path.
     */
    public function __invoke(Request $request, string $chargeId): Response
    {
        $charge = $this->api->readCharge($chargeId);
        if ($charge instanceof Refusal) {
            return $this->pages->refusedPage($charge, 'readCharge', 'Settle the charge manually');
        }

        return new Response($this->views->make('admin.money.payments.settleCharge', [
            'charge' => $charge,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
