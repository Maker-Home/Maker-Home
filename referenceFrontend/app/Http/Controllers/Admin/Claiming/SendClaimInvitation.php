<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Claiming;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/claiming/people/{personId}/invitation`: send one person the link that claims their record
 * (docs/design.md MIG-4, W-72), from the button of their row, and go back to the Claiming page. The
 * server sends it after it answers. A person who signs in already, holds a link that still works or
 * one on its way, or is held back is refused, and the API's words say so at the top of the page.
 */
final readonly class SendClaimInvitation
{
    /** The form's name, for its idempotency key. */
    public const string FORM = 'claimInvitation';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The Claiming page.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The row's form, with its idempotency key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $sent = $this->api->sendClaimInvitation($personId, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->answers->actionRefused($sent, 'sendClaimInvitation', ['personId' => $personId], $request);
        }

        return $this->answers->done($this->urls->previous($this->urls->route('admin.claiming.index')), 'The link is on its way to '.$sent->person->name.'.');
    }
}
