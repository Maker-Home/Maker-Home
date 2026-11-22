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
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\PersonPowers;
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
 * with its includes beside it, where the person stands in each agreement with each signature (AGR-2,
 * AGR-7), their ID checks (MEM-18), and their certification holdings, for the card What they can do, each
 * of which the answer says whether this caller may be given. Every membership ever held
 * (listPersonMemberships) is read only when the page is opened to show the memberships that have ended
 * (`memberships=all`), or at a later page of them. The extra items the person holds, ended ones among
 * them (listPersonRecurringItems), are read where the caller may see holdings (SVC-12). The person's private photo
 * (readPersonPrivatePhoto, MEM-13, MEM-18) is read where the caller may read people and the record
 * says there is one (`privatePhoto`), and drawn into the page as the member's own photo is
 * ({@see PictureData}). The person's own photo (readPersonPhoto, MEM-13), part of their profile, is read
 * where the read gave their contact details, which are of the same class, and says they have one
 * (`hasPhoto`), and drawn into the Details card alike. Where the record says there is no photo, none is
 * asked for, and a refusal of a photo asked for is drawn as any refused part is. Where the Sign-in card
 * is drawn, the record is not the caller's own, the caller may end a person's sign-ins and revoke their
 * tokens (`members.signIn.revoke`, with the reach to see the person), and the record shows their sign-in
 * (`secondFactorSetUp`), the first page of where the person is signed in and of their personal tokens
 * is read ({@see PersonSignIns}); the card is drawn disabled where the record does not show the
 * person's sign-in, or the API answers that the caller is not shown it. The page reads nothing else when it opens (R582): the certifications are the Access tab's, the registrations and the no-shows the Registrations tab's, the messages and the channels the Messages tab's, the activity and the ways to the history the Activity tab's, the chat
 * services are read by the form that links a chat account, the roll is searched by the forms that add a
 * guardian and that merge. The card What they can do, drawn where the record carries the person's roles,
 * says what each role and each certification that carries permissions gives them ({@see PersonPowers}): the
 * record is read with its include of the person's certification holdings too, which the API gives where
 * the caller may see them, and the roles, each certification that carries permissions and, where a source
 * carries an extra permission, the catalogue are read. A part the API refuses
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
     * the same fact, and a press that changes the person also every part that holds a form carrying the
     * person's version tag (App\Support\Admin\RecordTags), the head and the Details card, so a second
     * press sends the new tag. Suspend and Reinstate change the standing, in the head and on the memberships.
     */
    public const string STANDING = 'personHead membershipsList personDetails';

    /**
     * Reset second factor: the head's button, the Sign-in card's line, and the Sign-ins and tokens card,
     * since a reset ends the person's other sign-ins.
     */
    public const string SECOND_FACTOR = 'personHead personSignIn personSignIns';

    /** Edit details: the Details card and the names in the head. */
    public const string DETAILS = 'personDetails personHead';

    /** Resend confirmation email: the Details card, which says whether the email address is confirmed. */
    public const string EMAIL = 'personDetails';

    /** Check ID: the ID check card and the legal name in the head, which a check accepts. */
    public const string IDENTITY = 'identityChecks personHead';

    /** Add a photo and Replace: the Private photo card, and the head and the Details card, which carry the person's tag. */
    public const string PHOTO = 'personPrivatePhoto personHead personDetails';

    /** Record a paper waiver and Attach the scan: the Agreements card. */
    public const string AGREEMENTS = 'personAgreements';

    /**
     * Add sign-in email and Change sign-in email: the Sign-in card, and the Sign-ins and tokens card, since
     * a change ends the person's other sign-ins.
     */
    public const string SIGN_IN = 'personSignIn personSignIns';

    /** End, Revoke and Sign out everywhere: the Sign-ins and tokens card. */
    public const string SIGN_INS = 'personSignIns';

    /** Add or remove a guardian: the Guardians card. */
    public const string GUARDIANS = 'personGuardians';

    /** Import now: the Import card, which shows the run it started. */
    public const string IMPORT = 'personImport';

    /**
     * The paged parts of the page, the memberships and the sign-ins and tokens, which each of its pagers
     * redraws together, so the address describes the screen.
     */
    public const string PAGED = 'membershipsList personSignIns';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a part's refusal fit to show.
     * @param  IdempotencyKeys  $keys  The idempotency keys of the forms that take one.
     * @param  OrganizationTime  $time  The organization's time zone, which times are shown in.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  PersonSignIns  $signIns  The person's sign-in sessions and personal tokens, for the Sign-ins and tokens card.
     * @param  Factory  $views  Blade.
     * @param  PersonPowers  $powers  What they can do, for the card of it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Stepping $stepping,
        private PersonSignIns $signIns,
        private Factory $views,
        private PersonPowers $powers,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the memberships', the sign-in sessions' and the personal tokens' cursors, the run a refresh started and the list's address in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $cursors = [];
        foreach (self::CURSORS as $part => $name) {
            $value = $request->query($name);
            $cursors[$part] = is_string($value) && $value !== '' ? $value : null;
        }
        $person = $this->api->readPerson($personId, PersonInclude::Agreements->value.','.PersonInclude::IdentityChecks->value.','.PersonInclude::CertificationHoldings->value);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Person');
        }
        $agreements = self::included($person, PersonInclude::Agreements, $person->included?->agreements);
        $allMemberships = $request->query(array_key_first(self::ALL_MEMBERSHIPS)) === self::ALL_MEMBERSHIPS['memberships'] || $cursors['memberships'] !== null;
        $may = $this->may();
        $signInShown = $person->secondFactorSetUp !== null || $this->access->holds(PermissionKey::MembersSignInAddressChangeForAnother);
        $ownRecord = $this->access->id() === $person->id;
        $signIns = $person->secondFactorSetUp !== null && $may['mayRevokeSignIns'] && ! $ownRecord
            ? $this->signIns->of($personId, $this->access->id(), FormInput::query($request, PersonSignIns::SESSIONS_CURSOR), FormInput::query($request, PersonSignIns::TOKENS_CURSOR))
            : null;

        return new Response($this->views->make('admin.people.show', [
            'person' => $person,
            ...$may,
            'signInsRevocable' => PersonSignIns::revocableBy($this->access, $person->id),
            'currentPerson' => $this->access,
            'birthShown' => $person->dateOfBirth !== null || $this->access->holds(PermissionKey::MembersPersonViewAge),
            'signInShown' => $signInShown,
            'signIns' => $signIns,
            'agreementsShown' => $agreements !== null || $this->access->holds(PermissionKey::MembersAgreementRecordPaper),
            'cursors' => $cursors,
            'looksLike' => self::looksLike($request),
            'allMemberships' => $allMemberships,
            'memberships' => $allMemberships && $this->access->holds(PermissionKey::MembersMembershipView)
                ? $this->part($this->api->listPersonMemberships($personId, $cursors['memberships']), 'listPersonMemberships') : null,
            'recurringItems' => $this->access->holds(PermissionKey::MembersRecurringItemView)
                ? $this->part($this->api->listPersonRecurringItems($personId), 'listPersonRecurringItems') : null,
            'agreements' => $agreements,
            'identityChecks' => self::included($person, PersonInclude::IdentityChecks, $person->included?->identityChecks),
            'ownRecord' => $ownRecord,
            'personPhoto' => $person->contactPoints !== null ? $this->personPhoto($person) : null,
            'privatePhoto' => $this->access->holds(PermissionKey::MembersPersonView) ? $this->privatePhoto($person) : null,
            'refreshRun' => $this->refreshRun($request, $personId),
            'powers' => $person->roles === null ? null : $this->powers->of($person->roles, $person->included?->certificationHoldings),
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
            'maySuspend' => $this->access->holds(PermissionKey::MembersPersonSuspend),
            'mayReset' => $this->access->holds(PermissionKey::MembersSecondFactorReset),
            'mayMerge' => $this->access->holds(PermissionKey::MembersPersonList) && ($this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn)),
            'mayReviewMerge' => $this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn),
            'mayEdit' => $this->access->holds(PermissionKey::MembersPersonUpdate) || $this->access->holds(PermissionKey::MembersPersonCorrect),
            'mayUpdate' => $this->access->holds(PermissionKey::MembersPersonUpdate),
            'maySetPhoto' => $this->access->holds(PermissionKey::MembersPrivatePhotoSet),
            'mayAssignMembership' => $this->access->holds(PermissionKey::MembersMembershipAssign),
            'mayViewMemberships' => $this->access->holds(PermissionKey::MembersMembershipView),
            'mayListReferrals' => $this->access->holds(PermissionKey::MembersMembershipList),
            'mayGive' => $this->access->holds(PermissionKey::MembersRecurringItemAssign),
            'mayRecord' => $this->access->holds(PermissionKey::MembersAgreementRecordPaper),
            'mayCheckIdentity' => $this->access->holds(PermissionKey::MembersIdentityCheckRecord),
            'mayChangeSignIn' => $this->access->holds(PermissionKey::MembersSignInAddressChangeForAnother),
            'mayRevokeSignIns' => $this->access->holds(PermissionKey::MembersSignInRevoke) && $this->access->holds(PermissionKey::MembersPersonView),
            'mayAddGuardian' => $this->access->holds(PermissionKey::MembersGuardianManage) && $this->access->holds(PermissionKey::MembersPersonList),
            'mayRemoveGuardian' => $this->access->holds(PermissionKey::MembersGuardianManage),
            'mayRefresh' => $this->access->holds(PermissionKey::MembersPersonRefresh),
        ];
    }

    /**
     * The person's photo as the Details card draws it: the picture as a `data:` address, false where the
     * record says there is none, or the refusal of its read fit to show.
     *
     * @param  Person  $person  The person, as read.
     */
    private function personPhoto(Person $person): string|false|ShownRefusal
    {
        if ($person->hasPhoto !== true) {
            return false;
        }
        $photo = $this->api->readPersonPhoto($person->id);

        return $photo instanceof FileAnswer ? PictureData::of($photo) ?? false : $this->refusals->forPerson($photo, 'readPersonPhoto');
    }

    /**
     * The person's private photo as its card draws it: the picture as a `data:` address, false where
     * the record says there is none, or the refusal of its read fit to show.
     *
     * @param  Person  $person  The person, as read.
     */
    private function privatePhoto(Person $person): string|false|ShownRefusal
    {
        if ($person->privatePhoto === null) {
            return false;
        }
        $photo = $this->api->readPersonPrivatePhoto($person->id);

        return $photo instanceof FileAnswer ? PictureData::of($photo) ?? false : $this->refusals->forPerson($photo, 'readPersonPrivatePhoto');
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
            // One kept before the API gave each record its version tag has none, and is not drawn.
            if (is_array($summary) && is_string($summary['id'] ?? null) && is_string($summary['etag'] ?? null) && is_string($summary['name'] ?? null)) {
                $people[] = new PersonSummary($summary['id'], $summary['etag'], $summary['name']);
            }
        }

        return $people;
    }
}
