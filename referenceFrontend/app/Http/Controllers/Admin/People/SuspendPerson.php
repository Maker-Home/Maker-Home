<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SuspendPersonRequest;
use App\Services\Admin\FormOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/suspension`: suspend a person at once, with a reason (docs/design.md
 * MEM-10, suspendPerson). The API asks a fresh proof each time, so the first answer sends the browser to
 * give one, and the form is sent again from the page it comes back to. A person already suspended is
 * refused, in the API's words.
 */
final readonly class SuspendPerson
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
     * @param  Request  $request  The form's request, with the reason.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $reason = (new PersonInput($request))->text('reason');
        $backTo = $this->pages->person($personId);
        $suspended = $this->api->suspendPerson($personId, new SuspendPersonRequest($reason));
        if ($suspended instanceof Refusal) {
            return $this->outcome->refused($request, $suspended, 'suspendPerson', 'suspend', $backTo, ['personId' => $personId]);
        }

        return $this->outcome->done($request, $backTo, 'The person is suspended. Their sign-in sessions have ended.');
    }
}
