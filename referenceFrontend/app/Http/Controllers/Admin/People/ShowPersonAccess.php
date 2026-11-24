<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/access`: the Access tab of one person's page (docs/design.md ADM-2,
 * ACC-4, ACC-6, ACC-13, CERT-6, CERT-9): what lets the person in and onto machines. The certifications
 * they hold, revoked ones among them (listPersonCertificationHoldings), their access cards, unassigned ones
 * among them (listAccessCards), and the phones enrolled for their badge, revoked ones among them
 * (listBadgeEnrollments), each read only where the caller may see it (R582); a card the caller may not
 * see is left out whole, and a refused read draws its refusal in its card. The cards and the badge are
 * read ten at a time, each by a cursor of its own in the query. Under them, the way to the person's scans
 * at doors and machines, the access record filtered to the person, which the page reads nothing of. A
 * person the caller may not see is the API's refusal, as on the Overview. No number of a card is shown.
 * A card is assigned, and a current one replaced, in a modal ({@see ShowAssignAccessCard}).
 */
final readonly class ShowPersonAccess
{
    /** The query's name of the access cards' cursor. */
    public const string CARDS_CURSOR = 'accessCardsCursor';

    /** The query's name of the badge's phones' cursor. */
    public const string PHONES_CURSOR = 'phonesCursor';

    /** The part Assign card, Replace and Unassign redraw in place (public/assets/parts.js): the Access cards card. */
    public const string CARDS = 'personAccessCards';

    /** The part Revoke redraws in place: the Badge card. */
    public const string BADGE = 'personBadge';

    /** The paged parts of the page, which each of its pagers redraws together, so the address describes the screen. */
    public const string PAGED = 'personAccessCards personBadge';

    /** How many cards or phones a page shows. */
    private const int PAGE = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a card's refusal fit to show.
     * @param  OrganizationTime  $time  The organization's time zone, which the day of a grant is told in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cards' and the phones' cursors in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Access');
        }
        $cardsCursor = FormInput::query($request, self::CARDS_CURSOR);
        $phonesCursor = FormInput::query($request, self::PHONES_CURSOR);

        return new Response($this->views->make('admin.people.access', [
            'person' => $person,
            'currentPerson' => $this->access,
            'maySuspend' => $this->access->holds(PermissionKey::MembersPersonSuspend),
            'mayReset' => $this->access->holds(PermissionKey::MembersSecondFactorReset),
            'signInsRevocable' => PersonSignIns::revocableBy($this->access, $person->id),
            'mayMerge' => $this->access->holds(PermissionKey::MembersPersonList) && ($this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn)),
            'mayGrant' => $this->access->holds(PermissionKey::CertificationsCertificationHoldingCreate),
            'mayRevoke' => $this->access->holds(PermissionKey::CertificationsCertificationHoldingRevoke),
            'mayAssign' => $this->access->holds(PermissionKey::AccessAccessCardCreate),
            'mayUnassign' => $this->access->holds(PermissionKey::AccessAccessCardDelete, PermissionKey::AccessAccessCardMineDelete),
            'mayRevokeBadge' => $this->access->holds(PermissionKey::AccessBadgeEnrollmentDelete, PermissionKey::AccessBadgeEnrollmentMineDelete),
            'mayViewScans' => $this->access->holds(PermissionKey::AccessRecordView),
            'certifications' => $this->access->holds(PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView)
                ? $this->part($this->api->listPersonCertificationHoldings($personId), 'listPersonCertificationHoldings') : null,
            'accessCards' => $this->access->holds(PermissionKey::AccessAccessCardView, PermissionKey::AccessAccessCardMineView)
                ? $this->part($this->api->listAccessCards($personId, $cardsCursor, self::PAGE), 'listAccessCards') : null,
            'phones' => $this->access->holds(PermissionKey::AccessBadgeEnrollmentView, PermissionKey::AccessBadgeEnrollmentMineView)
                ? $this->part($this->api->listBadgeEnrollments($personId, $phonesCursor, self::PAGE), 'listBadgeEnrollments') : null,
            'zone' => $this->time->zone(),
        ])->render());
    }

    /**
     * The name of the form of a row's act on its page, which its refusal is drawn beside.
     *
     * @param  string  $id  The access card's or the phone's id.
     */
    public static function formFor(string $id): string
    {
        return 'access'.$id;
    }

    /**
     * One card of the page as the API answered it: the answer, or its refusal fit to show.
     *
     * @template T of object
     *
     * @param  T|Refusal  $answer  The API's answer.
     * @param  string  $operation  The operation, for the log.
     * @return T|ShownRefusal
     */
    private function part(object $answer, string $operation): object
    {
        return $answer instanceof Refusal ? $this->refusals->forPerson($answer, $operation) : $answer;
    }
}
