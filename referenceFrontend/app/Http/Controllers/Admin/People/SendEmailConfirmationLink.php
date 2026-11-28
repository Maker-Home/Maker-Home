<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/emailConfirmationLinks`: send again the link that confirms the
 * person's email address is theirs (docs/design.md SEC-14, sendEmailConfirmationLink), offered while it
 * is not confirmed, for one whose link was lost, used up or ran out. The API answers the same whether or
 * not a link went, so the page says only that one goes where it can. The form carries the idempotency
 * key its page drew, so a press repeated after an unsure answer sends no second link.
 */
final readonly class SendEmailConfirmationLink
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        // Back to the page with the list it was opened from, so its head keeps its stepping.
        $backTo = $this->pages->person($personId, ChangeCourse::listOf($request));
        $sent = $this->api->sendEmailConfirmationLink($personId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendEmailConfirmationLink', 'emailLink', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'A confirmation link is on its way, if the address can get one. An earlier link still works.');
    }
}
