<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/programs/{programId}/instructors/{personId}`: take a person off a program's instructors
 * (docs/design.md CERT-11, removeProgramInstructor), from the "are you sure" of Remove on their row of the
 * Instructors card. The API revokes their certification for the program's teachers; they stay on the classes
 * they are named on. A refusal is shown in the server's words, inside the card. Back to the program's page.
 */
final readonly class RemoveProgramInstructor
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The program's page.
     * @param  AdminResponses  $responses  Where the browser goes next.
     * @param  FormOutcome  $outcome  Back to the page with a refusal, named for the card.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminResponses $responses,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form, which carries nothing but its path.
     * @param  string  $programId  The program's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $programId, string $personId): RedirectResponse
    {
        $removed = $this->api->removeProgramInstructor($programId, $personId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeProgramInstructor', ProgramInstructorCard::FORM, ProgramInstructorCard::backTo($request, $this->urls->route('admin.programs.show', ['programId' => $programId])), ['programId' => $programId, 'personId' => $personId]);
        }

        return $this->responses->shown($this->urls->route('admin.programs.show', ['programId' => $programId]), ShowProgram::INSTRUCTORS);
    }
}
