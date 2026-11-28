<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/guardians/{guardianPersonId}/removal`: untie a guardian from a person
 * (docs/design.md AGE-8, removeGuardian).
 */
final readonly class RemoveGuardian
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
     * @param  string  $guardianPersonId  The guardian's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $guardianPersonId): RedirectResponse
    {
        // Back to the page with the list it was opened from, so its head keeps its stepping.
        $backTo = $this->pages->person($personId, ChangeCourse::listOf($request));
        $removed = $this->api->removeGuardian($personId, $guardianPersonId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeGuardian', 'guardians', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The guardian was removed.');
    }
}
