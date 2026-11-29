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
 * `PATCH /portal/profile/children/{personId}`: the Save of a child's page, which is their form: a guardian
 * changes their child's contact details and emergency contact (docs/design.md W-87, PRM-15, `changePerson`),
 * each part as the form holds it, where anything was typed otherwise than the page was drawn with
 * ({@see DetailsInput}); a form sent with nothing changed makes no call and says so. Nothing else is read from
 * what is sent: a child's form offers no photo, no field of the organization's, no Use my Gravatar and no date
 * of birth. Only for a person the guardian's own record names among their children; anyone else is refused as
 * the API refuses a person not reached, and the API is not asked. It is sent to the child's page's own
 * address, which a refusal comes back to in the API's words, with what was typed; a change saved goes back
 * there too, which says so. The change goes with the version tag of the child's record the page was drawn with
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
     * @param  UrlGenerator  $urls  The child's page, which is the form.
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
        $page = $this->urls->route('portal.profile.child', ['personId' => $personId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $page);
        }
        $change = (new DetailsInput($request, false))->change();
        if ($change === null) {
            return $this->outcome->done($request, $page, UpdateProfile::NOTHING);
        }
        $changed = $this->api->changePerson($personId, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Their details were saved.');
    }
}
