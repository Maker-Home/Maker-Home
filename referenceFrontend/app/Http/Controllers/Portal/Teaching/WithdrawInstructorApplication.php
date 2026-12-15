<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/teaching/applications/{instructorApplicationId}`: Withdraw, on a row of "Your
 * applications" (`withdrawInstructorApplication`, docs/design.md EVT-41), behind the kit's "are you sure".
 * The Teaching page comes back and says "Application withdrawn" once; a refusal is shown at its top, in the
 * server's words.
 */
final readonly class WithdrawInstructorApplication
{
    /** The press's name, as its refusal names it. */
    public const string FORM = 'withdrawInstructorApplication';

    /** The field of a row's Withdraw that names its application, so that after a refusal only that row carries the tag that was sent. */
    public const string APPLICATION = 'instructorApplicationId';

    /** What the Teaching page says once the application is withdrawn. */
    public const string WITHDRAWN = 'Application withdrawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The Teaching page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form.
     * @param  string  $instructorApplicationId  The application.
     */
    public function __invoke(Request $request, string $instructorApplicationId): RedirectResponse
    {
        $teaching = $this->urls->route('portal.teaching');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawInstructorApplication', self::FORM, $teaching);
        }
        $withdrawn = $this->api->withdrawInstructorApplication($instructorApplicationId, $etag);
        if ($withdrawn instanceof Refusal) {
            return $this->outcome->refused($request, $withdrawn, 'withdrawInstructorApplication', self::FORM, $teaching);
        }

        return $this->outcome->done($request, $teaching, self::WITHDRAWN);
    }
}
