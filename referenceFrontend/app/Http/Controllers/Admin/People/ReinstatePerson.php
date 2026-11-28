<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/reinstatement`: lift a person's suspension (docs/design.md MEM-10,
 * reinstatePerson); their standing is whatever the recorded facts give. The API asks a reauthentication each
 * time, as for suspending. It goes with the person's version tag the box was drawn with
 * ({@see RecordTags}), so a person changed since the page was drawn is refused in the server's words.
 */
final readonly class ReinstatePerson
{
    /** The form's name on the person's page. */
    public const string FORM = 'reinstate';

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
        $backTo = $this->pages->person($personId, ChangeCourse::listOf($request));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'reinstatePerson', self::FORM, $backTo);
        }
        $reinstated = $this->api->reinstatePerson($personId, $etag);
        if ($reinstated instanceof Refusal) {
            return $this->outcome->refused($request, $reinstated, 'reinstatePerson', self::FORM, $backTo, ['personId' => $personId]);
        }

        return $this->outcome->done($request, $backTo, 'The suspension was lifted.');
    }
}
