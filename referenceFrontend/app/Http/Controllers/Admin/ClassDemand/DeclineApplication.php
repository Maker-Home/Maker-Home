<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\DeclineInstructorApplicationRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/classDemand/applications/{instructorApplicationId}/decline`: Decline, from the confirm box
 * of a row of the Applications tab (`declineInstructorApplication`, docs/design.md EVT-41), with the
 * reason the person is told and the key the row drew. The tab then says "Application declined" once; a
 * refusal is shown at its top in the server's words.
 */
final readonly class DeclineApplication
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
        return 'declineApplication-'.$instructorApplicationId;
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
            return $this->outcome->untagged($request, 'declineInstructorApplication', self::form($instructorApplicationId), $backTo);
        }
        $reason = FormInput::text($request, 'reason');
        $declined = $reason === ''
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Give the reason.', 'The frontend did not send the form: the reason is empty.', ['reason' => 'Give the reason.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->declineInstructorApplication($instructorApplicationId, new DeclineInstructorApplicationRequest($reason), $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($declined instanceof Refusal) {
            return $this->outcome->refused($request, $declined, 'declineInstructorApplication', self::form($instructorApplicationId), $backTo);
        }

        return $this->outcome->shown($request, $backTo, 'applicationsList');
    }
}
