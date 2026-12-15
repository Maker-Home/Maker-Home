<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\AddProgramInstructorRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\FormInput;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/programs/{programId}/instructors/{personId}`: add a person to a program's instructors
 * (docs/design.md CERT-11, addProgramInstructor), from Add on the page that finds them. The API grants them
 * the program's certification for its teachers, and asks for a recent reauthentication, so the first
 * answer may draw the dialog that confirms it is you, and its one answer sends the act again. A refusal is
 * shown in the server's words, back on the page that finds them with the words that were searched for,
 * which the form carries. Done, back to the program's page.
 */
final readonly class AddProgramInstructor
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The program's page.
     * @param  AdminResponses  $responses  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminResponses $responses,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries the words that were searched for.
     * @param  string  $programId  The program's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $programId, string $personId): RedirectResponse
    {
        $find = FormInput::filled($request, TypedWords::FIELD);
        $backTo = $this->urls->route('admin.programs.instructors.find', ['programId' => $programId, ...($find === null ? [] : [TypedWords::FIELD => $find])]);
        $added = $this->api->addProgramInstructor($programId, new AddProgramInstructorRequest($personId));
        if ($added instanceof Refusal) {
            return $this->responses->actionRefused($added, 'addProgramInstructor', ['programId' => $programId, 'personId' => $personId], $request, $backTo);
        }

        return $this->responses->shown($this->urls->route('admin.programs.show', ['programId' => $programId]), ShowProgram::INSTRUCTORS);
    }
}
