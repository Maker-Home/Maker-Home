<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\ImportRun;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\NoShows\NoShowHistory;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\PersonTabs;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PictureData;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}`: the Overview tab of one person's page (docs/design.md ADM-2, API-25,
 * readPerson), with only the fields the API answers for this caller, among them the household, the
 * memberships not ended and the roles the person holds now, which the record carries. The record is read
 * with one include beside it, where the person stands in each agreement with each signature (AGR-2,
 * AGR-7), and their ID checks (MEM-18), each of which the answer says whether this caller may be given. Every membership ever held
 * (listPersonMemberships) is read only when the page is opened to show the memberships that have ended
 * (`memberships=all`), or at a later page of them. The extra items the person holds, ended ones among
 * them (listPersonRecurringItems), are read where the caller may see holdings (SVC-12), and the
 * certifications the person holds, revoked ones among them (listPersonCertificationHoldings), where the
 * caller may see who holds certifications (CERT-6, CERT-9), and the person's blocks from registering for
 * missed classes with their no-shows (NoShowHistory), where the caller may read blocks (EVT-21). The person's orientation photo
 * (readPersonOrientationPhoto, MEM-13, MEM-18) is read where the caller may read people, and drawn into
 * the page as the member's own photo is ({@see PictureData}); the API answers not found where there is
 * none, and where the caller may not see it. The page reads nothing else when it opens (R582): the messages and the channels are the Messages tab's, the chat
 * services are read by the form that links a chat account, the roll is searched by the forms that add a
 * guardian and that merge, and the history is read on the audit trail's screen. A part the API refuses
 * shows its refusal in its place.
 *
 * Each card reads, and its one button opens a form of its own; an act the caller lacks the permission
 * for is drawn disabled, and the API still answers each (docs/codingStandards.md, Pages). The run a refresh from the import source started
 * (`refreshRun`) is read where the caller may refresh people. The button that sends the confirming link
 * again carries an idempotency key ({@see IdempotencyKeys}), so a press repeated after an unsure answer is
 * answered with the first. Times are shown in the organization's time zone.
 */
final readonly class ShowPerson
{
    /** The query's names of the parts' cursors. */
    public const array CURSORS = ['memberships' => 'membershipsCursor'];

    /** The query's name of the run a refresh from the import source started, to show its state. */
    public const string REFRESH_RUN = 'refreshRun';

    /** The query's name of the choice that shows every membership, ended ones among them, and its value. */
    public const array ALL_MEMBERSHIPS = ['memberships' => 'all'];

    /**
     * The parts of the page a press redraws in place (public/assets/parts.js), each drawn always, empty
     * where it shows nothing. Each set names, the part the press is made in first, every part that shows
     * the same fact. Suspend and Reinstate change the standing, in the head and on the memberships.
     */
    public const string STANDING = 'personHead membershipsList';

    /** Reset second factor: the head's button and the Sign-in card's line. */
    public const string SECOND_FACTOR = 'personHead personSignIn';

    /** Edit details: the Details card and the names in the head. */
    public const string DETAILS = 'personDetails personHead';

    /** Resend confirmation email: the Details card, which says whether the email address is confirmed. */
    public const string EMAIL = 'personDetails';

    /** Check ID: the ID check card and the legal name in the head, which a check accepts. */
    public const string IDENTITY = 'identityChecks personHead';

    /** Add a photo and Replace: the Orientation photo card. */
    public const string PHOTO = 'personOrientationPhoto';

    /** Record a paper waiver and Attach the scan: the Agreements card. */
    public const string AGREEMENTS = 'personAgreements';

    /** Add sign-in email and Change sign-in email: the Sign-in card. */
    public const string SIGN_IN = 'personSignIn';

    /** Add or remove a guardian: the Guardians card. */
    public const string GUARDIANS = 'personGuardians';

    /** Import now: the Import card, which shows the run it started. */
    public const string IMPORT = 'personImport';

    /**
     * The paged parts of the page, the memberships and the no-shows, which each of its pagers redraws
     * together, so the address describes the screen.
     */
    public const string PAGED = 'membershipsList noShowHistory';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a part's refusal fit to show.
     * @param  IdempotencyKeys  $keys  The idempotency keys of the forms that take one.
     * @param  OrganizationTime  $time  The organization's time zone, which times are shown in.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  NoShowHistory  $history  The person's no-shows and blocks, for the No-shows card.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Stepping $stepping,
        private NoShowHistory $history,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the memberships' and the no-shows' cursors, the run a refresh started and the list's address in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $cursors = [];
        foreach (self::CURSORS as $part => $name) {
            $value = $request->query($name);
            $cursors[$part] = is_string($value) && $value !== '' ? $value : null;
        }
        $person = $this->api->readPerson($personId, PersonInclude::Agreements->value.','.PersonInclude::IdentityChecks->value);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Person');
        }
        $agreements = self::included($person, PersonInclude::Agreements, $person->included?->agreements);
        $allMemberships = $request->query(array_key_first(self::ALL_MEMBERSHIPS)) === self::ALL_MEMBERSHIPS['memberships'] || $cursors['memberships'] !== null;

        return new Response($this->views->make('admin.people.show', [
            'person' => $person,
            ...$this->may(),
            'birthShown' => $person->dateOfBirth !== null || $this->access->holds(PermissionKey::MembersPersonViewAge),
            'signInShown' => $person->secondFactorSetUp !== null || $this->access->holds(PermissionKey::MembersSignInAddressChangeForAnother),
            'agreementsShown' => $agreements !== null || $this->access->holds(PermissionKey::MembersAgreementRecordPaper),
            'cursors' => $cursors,
            'looksLike' => self::looksLike($request),
            'allMemberships' => $allMemberships,
            'memberships' => $allMemberships && $this->access->holds(PermissionKey::MembersMembershipView)
                ? $this->part($this->api->listPersonMemberships($personId, $cursors['memberships']), 'listPersonMemberships') : null,
            'recurringItems' => $this->access->holds(PermissionKey::MembersRecurringItemView)
                ? $this->part($this->api->listPersonRecurringItems($personId), 'listPersonRecurringItems') : null,
            'certifications' => $this->access->holds(PermissionKey::CertificationsHoldingView)
                ? $this->part($this->api->listPersonCertificationHoldings($personId), 'listPersonCertificationHoldings') : null,
            'noShowHistory' => $this->access->holds(PermissionKey::EventsRegistrationBlockView)
                ? $this->history->of($personId, FormInput::query($request, NoShowHistory::CURSOR)) : null,
            'agreements' => $agreements,
            'identityChecks' => self::included($person, PersonInclude::IdentityChecks, $person->included?->identityChecks),
            'ownRecord' => $this->access->id() === $person->id,
            'orientationPhoto' => $this->access->holds(PermissionKey::MembersPersonView) ? $this->orientationPhoto($personId) : null,
            'refreshRun' => $this->refreshRun($request, $personId),
            'emailLinkKey' => $this->keys->forForm($request, 'emailLink'),
            'zone' => $this->time->zone(),
            'steps' => $this->stepping->steps($request, PeopleList::ROUTE, $personId, PersonTabs::OVERVIEW, 'personId'),
        ])->render());
    }

    /**
     * One include of the person as the read answered it: what was given, why it was not where the caller
     * may be given it, or null where the caller may not, which draws no card.
     *
     * @template T of object
     *
     * @param  Person  $person  The person as read.
     * @param  PersonInclude  $include  The include.
     * @param  T|null  $given  What the read gave of it; null where it gave none.
     * @return T|IncludeStatus|null
     */
    public static function included(Person $person, PersonInclude $include, ?object $given): ?object
    {
        if ($given !== null) {
            return $given;
        }
        if (self::among($person->includeWaiting ?? [], $include)) {
            return IncludeStatus::Waiting;
        }

        return self::among($person->includable ?? [], $include) ? IncludeStatus::Failed : null;
    }

    /**
     * Whether a list of includes, as the read answered it, holds one.
     *
     * @param  list<PersonInclude|string>  $includes  The list.
     * @param  PersonInclude  $include  The include.
     */
    private static function among(array $includes, PersonInclude $include): bool
    {
        foreach ($includes as $named) {
            if ($named === $include || $named === $include->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the caller holds the permission of each act the page draws, under the name the page's
     * partials read it by.
     *
     * @return array<string, bool>
     */
    private function may(): array
    {
        return [
            'mayViewBilling' => $this->access->holds(PermissionKey::MoneyAccountView),
            'maySuspend' => $this->access->holds(PermissionKey::MembersPersonSuspend),
            'mayReset' => $this->access->holds(PermissionKey::MembersSecondFactorReset),
            'mayMerge' => $this->access->holds(PermissionKey::MembersPersonList) && ($this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn)),
            'mayReviewMerge' => $this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn),
            'mayEdit' => $this->access->holds(PermissionKey::MembersPersonUpdate) || $this->access->holds(PermissionKey::MembersPersonCorrect),
            'mayUpdate' => $this->access->holds(PermissionKey::MembersPersonUpdate),
            'maySetPhoto' => $this->access->holds(PermissionKey::MembersOrientationPhotoSet),
            'mayAssignMembership' => $this->access->holds(PermissionKey::MembersMembershipAssign),
            'mayViewMemberships' => $this->access->holds(PermissionKey::MembersMembershipView),
            'mayGive' => $this->access->holds(PermissionKey::MembersRecurringItemAssign),
            'mayGrant' => $this->access->holds(PermissionKey::CertificationsHoldingGrant),
            'mayRevoke' => $this->access->holds(PermissionKey::CertificationsHoldingRevoke),
            'mayDecide' => $this->access->holds(PermissionKey::EventsRegistrationBlockDecide),
            'mayRecord' => $this->access->holds(PermissionKey::MembersAgreementRecordPaper),
            'mayCheckIdentity' => $this->access->holds(PermissionKey::MembersIdentityCheckRecord),
            'mayChangeSignIn' => $this->access->holds(PermissionKey::MembersSignInAddressChangeForAnother),
            'mayAddGuardian' => $this->access->holds(PermissionKey::MembersGuardianManage) && $this->access->holds(PermissionKey::MembersPersonList),
            'mayRemoveGuardian' => $this->access->holds(PermissionKey::MembersGuardianManage),
            'mayRefresh' => $this->access->holds(PermissionKey::MembersPersonRefresh),
            'mayViewAudit' => $this->access->holds(PermissionKey::SystemAuditView),
        ];
    }

    /**
     * The person's orientation photo as its card draws it: the picture as a `data:` address, false where
     * the API answers that there is none, or its refusal fit to show.
     *
     * @param  string  $personId  The person's id.
     */
    private function orientationPhoto(string $personId): string|false|ShownRefusal
    {
        $photo = $this->api->readPersonOrientationPhoto($personId);
        if ($photo instanceof FileAnswer) {
            return PictureData::of($photo) ?? false;
        }

        return $photo->error->code === RefusalCode::NotFound->value ? false : $this->refusals->forPerson($photo, 'readPersonOrientationPhoto');
    }

    /**
     * The run a refresh from the import source started, as the API answers it now: null where no run is
     * named, or the person may not refresh people.
     *
     * @param  Request  $request  The request, with the run's id in its query where a refresh just started one.
     * @param  string  $personId  The person's id.
     */
    private function refreshRun(Request $request, string $personId): ImportRun|ShownRefusal|null
    {
        $runId = $request->query(self::REFRESH_RUN);
        if (! is_string($runId) || $runId === '' || ! $this->access->holds(PermissionKey::MembersPersonRefresh)) {
            return null;
        }

        return $this->part($this->api->readPersonImportRefresh($personId, $runId), 'readPersonImportRefresh');
    }

    /**
     * One part of the page as the API answered it: the answer, or its refusal fit to show.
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

    /**
     * The people a person just made looks like, as the making flashed them.
     *
     * @param  Request  $request  The request.
     * @return list<PersonSummary>
     */
    private static function looksLike(Request $request): array
    {
        $flashed = $request->session()->get(CreatePerson::LOOKS_LIKE_KEY);
        if (! is_array($flashed)) {
            return [];
        }
        $people = [];
        foreach ($flashed as $summary) {
            if (is_array($summary) && is_string($summary['id'] ?? null) && is_string($summary['name'] ?? null)) {
                $people[] = new PersonSummary($summary['id'], $summary['name']);
            }
        }

        return $people;
    }
}
