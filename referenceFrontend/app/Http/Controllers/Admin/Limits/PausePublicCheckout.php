<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\PausePublicCheckoutRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/limits/checkout/pause`: pause public checkout, in one step, with the reason the admin
 * typed (`pausePublicCheckout`, docs/design.md SEC-12, SEC-29). It asks no reauthentication. While a
 * pause holds the API answers it as it is, so a second press changes nothing.
 *
 * The form is a page of its own, which the public checkout page opens in a modal
 * ({@see ShowPausePublicCheckout}). A refusal goes back to that page with what was typed, so the modal
 * draws the form again with the API's words; the public checkout page is where a pause leads.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class PausePublicCheckout
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  On to the public checkout page.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  RefusalsForPeople  $refusals  The API's refusal as the page shows it.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * Pause it.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.limits.pauseForm');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('pausePublicCheckout', $request, $backTo);
        }
        $paused = $this->api->pausePublicCheckout(new PausePublicCheckoutRequest(FormInput::text($request, 'reason')), $etag);
        if ($paused instanceof Refusal) {
            return $this->outcome->refusedShown($request, $this->refusals->forPerson($paused, 'pausePublicCheckout'), null, $this->urls->route('admin.limits.pauseForm'));
        }

        return $this->answers->done($this->urls->route('admin.limits.checkout'), 'Public checkout is paused. Nobody can pay on the public pages until it is resumed.');
    }
}
