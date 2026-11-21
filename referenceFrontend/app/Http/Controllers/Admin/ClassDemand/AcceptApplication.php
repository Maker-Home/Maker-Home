<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/classDemand/applications/{instructorApplicationId}/acceptance`: Accept, from the confirm
 * box of a row of the Applications tab (`acceptInstructorApplication`, docs/design.md EVT-41), with
 * nothing but the key the row drew. The person becomes an instructor of the course, and the tab then
 * says so once. A reauthentication the server asks for opens the dialog that confirms it is you, whose
 * answer sends the form again; any other refusal is shown at the tab's top in the server's words.
 */
final readonly class AcceptApplication
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The tab.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The name of a row's form, as its refusal names it.
     *
     * @param  string  $instructorApplicationId  The application.
     */
    public static function form(string $instructorApplicationId): string
    {
        return 'acceptApplication-'.$instructorApplicationId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $instructorApplicationId  The application.
     */
    public function __invoke(Request $request, string $instructorApplicationId): RedirectResponse
    {
        $backTo = ClassDemandTabs::asPressedOn($request, $this->urls->route('admin.classDemand.applications'));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'acceptInstructorApplication', self::form($instructorApplicationId), $backTo);
        }
        $accepted = $this->api->acceptInstructorApplication($instructorApplicationId, $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($accepted instanceof Refusal) {
            return $this->outcome->refused($request, $accepted, 'acceptInstructorApplication', self::form($instructorApplicationId), $backTo, ['instructorApplicationId' => $instructorApplicationId]);
        }

        return $this->outcome->done($request, $backTo, ($accepted->person->name ?? 'This person').' is an instructor of '.$accepted->course->name.'.');
    }
}
