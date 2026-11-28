<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SuspendPersonRequest;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/suspension`: suspend a person at once, with a reason (docs/design.md
 * MEM-10, suspendPerson). The API asks a reauthentication each time, so the first answer draws the dialog
 * that confirms it is you over the person's page, and its one answer sends the kept form again. A person
 * already suspended is refused, in the API's words. It goes with the person's version tag the box was drawn with
 * ({@see RecordTags}), so a person changed since the page was drawn is refused in the server's words.
 */
final readonly class SuspendPerson
{
    /** The form's name on the person's page. */
    public const string FORM = 'suspend';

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
        $backTo = $this->pages->person($personId, ChangeCourse::listOf($request));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'suspendPerson', self::FORM, $backTo);
        }
        $suspended = $this->api->suspendPerson($personId, new SuspendPersonRequest($reason), $etag);
        if ($suspended instanceof Refusal) {
            return $this->outcome->refused($request, $suspended, 'suspendPerson', self::FORM, $backTo, ['personId' => $personId]);
        }

        return $this->outcome->done($request, $backTo, 'The person is suspended and has been signed out everywhere.');
    }
}
