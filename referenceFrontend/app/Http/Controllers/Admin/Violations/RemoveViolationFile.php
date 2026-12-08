<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/violations/{violationId}/files/{violationFileId}`: Remove of a file on the violation's card
 * Files (docs/design.md VIO-8, removeViolationFile), behind its "are you sure": the file is deleted for good.
 * Back to the violation's page, the card redrawn in place, a refusal drawn in it. A person who may not change
 * violations is refused before anything is sent.
 */
final readonly class RemoveViolationFile
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The violation's page.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $violationId  The violation.
     * @param  string  $violationFileId  The file.
     */
    public function __invoke(Request $request, string $violationId, string $violationFileId): RedirectResponse
    {
        $back = $this->urls->route('admin.violations.show', ['violationId' => $violationId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('removeViolationFile')) {
            return $this->outcome->notPermitted($request, ShowViolation::REMOVE_FORM, $back);
        }
        $removed = $this->api->removeViolationFile($violationId, $violationFileId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeViolationFile', ShowViolation::REMOVE_FORM, $back);
        }

        return $this->outcome->shown($request, $back, ShowViolation::FILES);
    }
}
