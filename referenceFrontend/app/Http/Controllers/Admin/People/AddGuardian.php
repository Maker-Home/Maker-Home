<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AddGuardianRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Search\TypedWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/guardians`: tie an adult on record to a person under 18 as their
 * guardian (docs/design.md AGE-8, addGuardian). The guardian is chosen from the roll on Add guardian
 * ({@see FindGuardian}). A guardian who is not an adult, or a person who is not under 18, is refused in the
 * API's words, back on that search with the words that were searched for. Added, the browser goes to the
 * person's page.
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
        $input = new PersonInput($request);
        $added = $this->api->addGuardian($personId, new AddGuardianRequest($input->text('guardianPersonId')));
        if ($added instanceof Refusal) {
            $find = $input->textOrNone(TypedWords::FIELD);

            return $this->outcome->refused($request, $added, 'addGuardian', 'guardians', $this->pages->findGuardian($personId, $find, OpenedFrom::keptOrSent($request)));
        }

        return $this->outcome->shown($request, $this->pages->person($personId, OpenedFrom::keptOrSent($request)), ShowPerson::GUARDIANS);
    }
}
