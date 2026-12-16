<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\AppealNoShowRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\NoShows\NoShowForms;
use App\Services\Admin\FormOutcome;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/no-shows/{registrationId}/appeal`: Send appeal, from the modal Appeal opens
 * (docs/design.md EVT-22, appealNoShow), with the reason and the form's idempotency key, so a second press
 * appeals once. Sent, the browser goes back to the page it was opened from, which says so, and in the modal
 * the parts that show the no-show are drawn again (public/assets/parts.js). A reason left empty is refused
 * here and never sent; a refusal of the server comes back to the modal in its words, with the reason typed.
 */
final readonly class SendNoShowAppeal
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The pages.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Addresses $addresses,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the reason, its idempotency key and the page it comes back to.
     * @param  string  $registrationId  The no-show's registration, from the path.
     */
    public function __invoke(Request $request, string $registrationId): RedirectResponse
    {
        $form = $this->urls->route('portal.noShowAppeal.show', ['registrationId' => $registrationId, ...NoShowAppealForm::carried($request)]);
        $reason = FormInput::text($request, 'reason');
        $appealed = $reason === ''
            ? NoShowForms::noReason()
            : $this->api->appealNoShow($registrationId, new AppealNoShowRequest($reason), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($appealed instanceof Refusal) {
            return $this->outcome->refused($request, $appealed, 'appealNoShow', NoShowAppealForm::FORM, $form);
        }

        return $this->outcome->done($request, NoShowAppealForm::backTo($request, $this->urls, $this->addresses), NoShowAppealForm::DONE);
    }
}
