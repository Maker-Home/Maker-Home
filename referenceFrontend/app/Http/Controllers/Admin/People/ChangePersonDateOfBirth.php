<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonDateOfBirthRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/dateOfBirth`: correct a person's date of birth (docs/design.md AGE-1,
 * changePersonDateOfBirth), which only a role's permission allows, since a person's age band follows
 * from it. Left empty, it is sent as none on record.
 */
final readonly class ChangePersonDateOfBirth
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
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->pages->person($personId);
        $changed = $this->api->changePersonDateOfBirth($personId, new ChangePersonDateOfBirthRequest((new PersonInput($request))->textOrNone('dateOfBirth')));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePersonDateOfBirth', 'dateOfBirth', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The date of birth was changed.');
    }
}
