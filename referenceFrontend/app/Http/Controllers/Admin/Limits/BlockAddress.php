<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\BlockAddressRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/limits/blocked`: block an address or a range, until a time or until it is lifted
 * (`blockAddress`, docs/design.md SEC-7, SEC-29). The API refuses a range that holds the caller's own
 * address unless the form says to block it anyway, which a box on the form sends.
 *
 * The form is a page of its own, which the blocked addresses' page opens in a modal
 * ({@see ShowBlockAddress}). A refusal goes back to that page, whatever page it was sent from, with
 * what was typed, so the modal draws the form again with the API's words; the blocked addresses' page
 * is where a block that was made leads.
 */
final readonly class BlockAddress
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  On to the blocked addresses.
     * @param  AdminFeedback  $feedback  Keeps the refusal for the form's page.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you, where the API asks for it.
     * @param  RefusalsForPeople  $refusals  The API's refusal as the page shows it.
     * @param  OrganizationTime  $moments  Reads the end in the organization's zone.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private AdminFeedback $feedback,
        private Reauthentications $reauthentications,
        private RefusalsForPeople $refusals,
        private OrganizationTime $moments,
        private UrlGenerator $urls,
    ) {}

    /**
     * Block it.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $endsAt = $this->moments->fromField(FormInput::text($request, 'endsAt'), 'endsAt');
        if ($endsAt instanceof ShownRefusal) {
            return $this->backToTheForm($endsAt, $request);
        }
        $blocked = $this->api->blockAddress(new BlockAddressRequest(
            FormInput::text($request, 'range'),
            FormInput::text($request, 'reason'),
            $endsAt ?? Omitted::Field,
            FormInput::ticked($request, 'confirmOwnAddress') ? true : Omitted::Field,
        ));
        if ($blocked instanceof Refusal) {
            $next = $this->reauthentications->roundTrip($this->refusals->forPerson($blocked, 'blockAddress'), 'blockAddress', [], $request);

            return $next instanceof RedirectResponse ? $next : $this->backToTheForm($next, $request);
        }

        return $this->answers->done($this->urls->route('admin.limits.blocked'), 'The IP address is blocked. It can no longer reach the site.');
    }

    /**
     * Back to the form's own page with the refusal and what was typed.
     *
     * @param  ShownRefusal  $refusal  What to show.
     * @param  Request  $request  The form the person sent.
     */
    private function backToTheForm(ShownRefusal $refusal, Request $request): RedirectResponse
    {
        $this->feedback->refused($refusal);
        $request->flashExcept(['_token', '_method']);

        return new RedirectResponse($this->urls->route('admin.limits.blockForm'), 303);
    }
}
