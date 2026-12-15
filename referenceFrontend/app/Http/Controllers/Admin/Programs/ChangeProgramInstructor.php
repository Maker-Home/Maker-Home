<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeProgramInstructorRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/programs/{programId}/instructors/{personId}`: mark an instructor of a program active for it
 * or not (docs/design.md CERT-11, changeProgramInstructor), from Pause teaching or Resume teaching on their row
 * of the Instructors card. One press: it asks no reason and tells nobody. The form's `active` is `1` or `0`,
 * and anything else is refused with no call. A refusal is shown in the server's words, inside the card.
 * Back to the program's page. It goes with the version tag of the instructor's row as the list drew it ({@see
 * RecordTags}).
 */
final readonly class ChangeProgramInstructor
{
    /** The form's field that says active or not. */
    public const string ACTIVE = 'active';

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
     * @param  Request  $request  The row's form, with `active`.
     * @param  string  $programId  The program's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $programId, string $personId): RedirectResponse
    {
        $active = match (FormInput::sent($request, self::ACTIVE)) {
            '1' => true,
            '0' => false,
            default => null,
        };
        $backTo = ProgramInstructorCard::backTo($request, $this->urls->route('admin.programs.show', ['programId' => $programId]));
        if ($active === null) {
            return $this->responses->back(new ShownRefusal(RefusalCode::InvalidArgument->value, 'Choose whether the instructor is teaching or paused.', [self::ACTIVE => 'Choose one.']), $request, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeProgramInstructor', ProgramInstructorCard::FORM, $backTo);
        }
        $changed = $this->api->changeProgramInstructor($programId, $personId, new ChangeProgramInstructorRequest($active), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeProgramInstructor', ProgramInstructorCard::FORM, $backTo, ['programId' => $programId, 'personId' => $personId]);
        }

        return $this->responses->shown($this->urls->route('admin.programs.show', ['programId' => $programId]), ShowProgram::INSTRUCTORS);
    }
}
