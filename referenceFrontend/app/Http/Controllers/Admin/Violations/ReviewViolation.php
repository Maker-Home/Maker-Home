<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\ReviewViolationRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/violations/{violationId}/review`: record the board's review of a violation that counts
 * (docs/design.md VIO-5, reviewViolation), its words, as "warned, no further act": a review on the person's
 * newest counting violation takes them off the board's list. It goes with the version tag of the violation as
 * its form drew it ({@see RecordTags}). A refusal, a violation reviewed already or no longer counting among
 * them, goes back to the form in the server's words; a save redraws the page it was opened from
 * ({@see ViolationModals}). A person who may not review violations is refused before anything is sent.
 */
final readonly class ReviewViolation
{
    /** The form's name on its page. */
    public const string FORM = 'reviewViolation';

    /** The form's title. */
    public const string TITLE = 'Review';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  ViolationModals  $modals  Where the form leads back to.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private ViolationModals $modals,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `words`, where it was opened from and its tag.
     * @param  string  $violationId  The violation's id, from the path.
     */
    public function __invoke(Request $request, string $violationId): RedirectResponse
    {
        $form = $this->urls->route('admin.violations.review', ['violationId' => $violationId, ...ViolationModals::carried($request)]);
        if ($this->access->knownNotPermitted('reviewViolation')) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'reviewViolation', self::FORM, $form);
        }
        $reviewed = $this->api->reviewViolation($violationId, new ReviewViolationRequest(trim(FormInput::text($request, 'words'))), $etag);
        if ($reviewed instanceof Refusal) {
            return $this->outcome->refused($request, $reviewed, 'reviewViolation', self::FORM, $form);
        }

        return $this->outcome->shown($request, $this->modals->back($request, $violationId, $reviewed->personId), ViolationModals::parts($request));
    }
}
