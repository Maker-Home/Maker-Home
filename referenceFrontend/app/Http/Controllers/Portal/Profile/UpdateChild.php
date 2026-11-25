<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /portal/profile/children/{personId}`: a guardian changes their child's contact details and
 * emergency contact (docs/design.md W-87, PRM-15, `changePerson`), each part as the form holds it.
 * Only for a person the guardian's own record names among their children; anyone else is refused as the API
 * refuses a person not reached, and the API is not asked. A refusal goes back to the form's own page ({@see ShowChildForm}) in
 * the API's words, so a form sent from a modal is drawn again in it; a change saved goes to the child's
 * page, which says so. The change goes with the version tag of the child's record the form was drawn with
 * ({@see RecordTags}).
 */
final readonly class UpdateChild
{
    /** The form's name on the child's page. */
    public const string FORM = 'childDetails';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalAnswers  $answers  The page when the child is not theirs.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The child's page and the form's own page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The child's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse|Response
    {
        if (! $this->person->isGuardianOf($personId)) {
            return $this->answers->refusedPage(PortalRefusals::notAChild(), 'changePerson', 'Your child');
        }
        $backTo = $this->urls->route('portal.profile.child.edit', ['personId' => $personId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $backTo);
        }
        $changed = $this->api->changePerson($personId, (new DetailsInput($request))->change(), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.profile.child', ['personId' => $personId]), 'Their details were saved.');
    }
}
