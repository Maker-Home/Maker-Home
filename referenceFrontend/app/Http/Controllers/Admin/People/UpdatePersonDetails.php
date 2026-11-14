<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UpdatePersonDetailsRequest;
use App\Services\Admin\FormOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/details`: change a person's contact details (docs/design.md MEM-13,
 * updatePersonDetails): the email address messages go to, the phone, the postal address and the
 * emergency contact, each as the form holds it, a part left empty as none. While the import source is
 * in charge of the email address and the phone the form does not carry them, and they are left out of
 * the change, so the postal address and the emergency contact are still entered here (MIG-25); a change
 * the API refuses is shown in its words.
 */
final readonly class UpdatePersonDetails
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
        $input = new PersonInput($request);
        $backTo = $this->pages->person($personId);
        $changed = $this->api->updatePersonDetails($personId, new UpdatePersonDetailsRequest(
            $input->textOrNoneIfSent('email'),
            $input->textOrNoneIfSent('phone'),
            $input->postalAddress(),
            $input->emergencyContact(),
        ));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'updatePersonDetails', 'details', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The details were saved.');
    }
}
