<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/guardians`: tie an adult on record to a person under 18 as their
 * guardian (docs/design.md AGE-8, addGuardian). The guardian is chosen from the roll on the person's
 * page. A guardian who is not an adult, or a person who is not under 18, is refused in the API's words.
 */
final readonly class AddGuardian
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
     * @param  Request  $request  The form's request, with the guardian's id.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->pages->person($personId);
        $added = $this->api->addGuardian($personId, (new PersonInput($request))->text('guardianPersonId'));
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addGuardian', 'guardians', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The guardian was added.');
    }
}
