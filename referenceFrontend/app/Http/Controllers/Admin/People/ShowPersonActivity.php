<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/activity`: the Activity tab of one person's page (docs/design.md ADM-2,
 * SEC-8, AUD-7): one list in time order, newest first, of what the person did and what happened to them,
 * as listPersonActivity answers it, fifty lines at a time by the cursor `activityCursor`, narrowed to one
 * type by `types`. The types offered, their order and what the caller may see of each line are the
 * server's: the page draws the types it was offered and the lines it was given, and works out none of
 * them. Under it, the History card, the two ways to the audit trail. The list is read only where the
 * caller may read a person's activity; without that permission the kit's sentence stands in the Activity
 * card's place and nothing of it is read, and opened by its address by a caller who may read neither the
 * activity nor the audit trail, the tab's panel holds that sentence alone. A refused read draws its refusal in the card. A
 * person the caller may not see is the API's refusal, as on the Overview.
 */
final readonly class ShowPersonActivity
{
    /** The query's name of the list's cursor. */
    public const string CURSOR = 'activityCursor';

    /** The query's name of the type the list is narrowed to. */
    public const string TYPES = 'types';

    /** The part of the Activity card, which its types' links and Older redraw. */
    public const string PART = 'personActivity';

    /** How many lines a page shows. */
    private const int PAGE = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes the card's refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the type and the cursor in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Activity');
        }
        $types = FormInput::query($request, self::TYPES);
        $activity = null;
        if ($this->access->holds(PermissionKey::MembersActivityView)) {
            $read = $this->api->listPersonActivity($personId, $types, FormInput::query($request, self::CURSOR), self::PAGE);
            $activity = $read instanceof Refusal ? $this->refusals->forPerson($read, 'listPersonActivity') : $read;
        }

        return new Response($this->views->make('admin.people.activity', [
            'person' => $person,
            'currentPerson' => $this->access,
            'maySuspend' => $this->access->holds(PermissionKey::MembersPersonSuspend),
            'mayReset' => $this->access->holds(PermissionKey::MembersSecondFactorReset),
            'mayMerge' => $this->access->holds(PermissionKey::MembersPersonList) && ($this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn)),
            'mayViewAudit' => $this->access->holds(PermissionKey::SystemAuditEntryView),
            'activity' => $activity,
            'types' => $types,
        ])->render());
    }
}
