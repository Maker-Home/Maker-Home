<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Support\Permissions\StartingRoles;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\HolderAskers;
use Tests\Support\Permissions\Holders\HoldersTable;

/**
 * Nobody gains or loses by holding permissions one by one (docs/design.md PRM-1, PRM-3): every asker of a
 * permission, asked by every type of caller on the sample set, answers as the table of holders written from the
 * code before the change says, cell by cell, with the status and, for a refusal, its code. A cell may differ only
 * where the design names the change, and each such cell is allowed here by a rule that cites it:
 *
 * - the sixteen operations a narrowed personal token without the admin work is now refused at its scope step
 *   (the design's section 9, "Sixteen operations change the refusal"), for those tokens alone;
 * - the eight operations whose scope moves with their resource (section 9, "Eight operations change scope"):
 *   the token of the area they leave is refused by its scope, and the token of the area they join answers what
 *   the other answered before;
 * - the operations whose body changed are asked with their body as the code now takes it (the design's sections
 *   3 and 12), so their cells are compared, not allowed; of these, the callers the table made through a record
 *   its path named, which the path no longer names, cannot be made;
 * - an instructor of the class pointing a check-in tablet at it (HW-11), a caller the table could not make while
 *   the tablet's id was in the path (a gap of the measuring), which the code now answers as the requirement says;
 * - a change of an item's tax class by the token of Money that changes with the admin work: the item moved to
 *   Members (the design's section 8, "Three resources move between areas"), and the tool reads the tag it sends
 *   as another caller than the one that writes, whose tag shows a field of Members it does not see;
 * - the six starting roles but the system admin reading one person's referrals (PRM-3, package PO-R1): each
 *   was given `members.personReferral.view` beside `members.referral.view`, so each is now answered, is
 *   shown the five fields of a referral that permission reads, and a board member whose powers are not live
 *   is refused for want of a second factor where it was refused for want of the permission;
 * - registering a family (the design of registering a family, sections 3 and 4): `events.eventRegistration.mine.create`
 *   is given through `payer` and `householdAdult` too, so the payer of the path's person's household and another
 *   adult of it are permitted to register them, and answered as the person and their guardian are
 *   ({@see self::GIVEN_REGISTERING}).
 *
 * An operation the table never measured that previews another ({@see self::PREVIEWS}) has no row of the table to be
 * compared with: a preview asks what it previews, so each caller is held to the previewed operation's cell as now
 * measured, permitted where that one is permitted (whatever the body then makes of it) and refused with the same
 * code where that one is refused, and any caller for whom the two differ fails.
 *
 * Before it compares, each `404:notFound` cell of the table is passed through the refusal codes' rule (SEC-10, the
 * design's section 9; {@see self::table()}): not permitted is 403 whether or not the record exists, and 404 is
 * only for a permitted caller where the record is not there. The rules above apply to a cell first.
 *
 * It asks every operation of the API about seventy times, so it is in the group slow, which the default run
 * leaves out and a landing runs: `mh test phpunit integration --group slow`. `MH_HOLDERS_REPORT`, a path, writes
 * every cell that differs there with the rule that allows it, or none.
 */
#[Group('slow')]
final class HoldersTableTest extends HoldersTable
{
    /**
     * The operations whose refusal to a narrowed personal token without the admin work becomes `scopeExcludes`.
     *
     * @var list<string>
     */
    private const array SCOPE_EXCLUDES = [
        'listAllPersonalTokens', 'listGivenRoles', 'listPermissions', 'listPermissionHolders', 'listRoles', 'readRole', 'listLegacySubscriptions',
        'readLegacySubscriptionComparison', 'listRosterTypes', 'listClassRequests', 'listTeachingOffers', 'listInstructorApplications', 'listInstructorEarnings',
        'listInstructorPayments', 'listInstructorPaymentsDue', 'listCertificationHoldings',
    ];

    /**
     * The starting roles given `members.personReferral.view` by PRM-3, as the table names its callers.
     *
     * @var list<string>
     */
    private const array GIVEN_PERSON_REFERRALS = ['boardMember', 'membership', 'treasurer', 'events', 'communications', 'frontDesk'];

    /**
     * The fields of one person's referrals that the starting roles given `members.personReferral.view` are now shown.
     *
     * @var list<string>
     */
    private const array PERSON_REFERRAL_FIELDS = ['field:referral.detail', 'field:referral.qualifiesOn', 'field:referral.referred', 'field:referral.reward', 'field:referral.settledAt'];

    /**
     * The operations whose scope moves with their resource: the area a narrowed token reached them by, and the
     * area it reaches them by now.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array SCOPE_MOVES = [
        'createPlan' => ['money', 'members'],
        'changePlan' => ['money', 'members'],
        'createItem' => ['money', 'members'],
        'changeItem' => ['money', 'members'],
        'addItemPicture' => ['money', 'members'],
        'removeItemPicture' => ['money', 'members'],
        'setDocumentSigning' => ['members', 'messages'],
        'clearDocumentSigning' => ['members', 'messages'],
    ];

    /**
     * The operations whose path no longer names the one added, which moved to the body (the design's section
     * 3, and the ruling on review S5 in the allowed differences of the contract), with the relationships the
     * table reached that one by: a caller who stands in them to it cannot be made from the path.
     *
     * @var array<string, list<string>>
     */
    private const array ADDED_BY_BODY = [
        'addCourseInstructor' => ['own', 'payer', 'householdAdult', 'householdUnder18', 'guardian', 'child', 'scopeSubject', 'student'],
    ];

    /**
     * What a role that held members at view and events at edit held, each permission named: the body the
     * table asked a certification's permissions with.
     *
     * @var list<string>
     */
    private const array MEMBERS_VIEW_EVENTS_EDIT = [
        'members.activity.view', 'members.agreementSignature.view', 'members.freeMonthGrant.view', 'members.itemUnit.view', 'members.itemWaitlistEntry.view',
        'members.membership.view', 'members.person.identify', 'members.person.view', 'members.personList.view', 'members.personPhoto.view', 'members.plan.view',
        'members.privatePhoto.view', 'members.recurringItem.view', 'members.referral.view', 'events.checkInSignatureRequest.create', 'events.checkInTablet.create',
        'events.checkInTablet.delete', 'events.checkInTablet.view', 'events.classRequest.delete', 'events.classRequest.edit', 'events.classRequest.view',
        'events.closure.view', 'events.course.view', 'events.courseInstructor.view', 'events.demand.view', 'events.event.submitAttendance', 'events.event.view',
        'events.eventAttendance.edit', 'events.eventCheckIn.create', 'events.eventCheckIn.delete', 'events.eventCheckIn.edit', 'events.eventPublisher.view',
        'events.eventPurchase.view', 'events.eventRegistration.view', 'events.eventRegistrationSearch.view', 'events.eventRoster.view',
        'events.eventWaitlistEntry.view', 'events.instructorApplication.view', 'events.noShowAppeal.view', 'events.registrationBlock.view',
        'events.signatureRequest.create', 'events.teachingOffer.view', 'events.timeEntry.view',
    ];

    /**
     * The operations of the website directory, switched off until its form is decided again (DIR-1 to DIR-5): their
     * rows stay in the table, and no cell of theirs is compared while the API does not offer them.
     *
     * @var list<string>
     */
    private const array SWITCHED_OFF = ['changeWebsiteDirectoryListing', 'readWebsiteDirectoryEntry', 'readWebsiteDirectoryListing', 'readWebsiteDirectoryPhoto', 'searchWebsiteDirectory'];

    /**
     * The callers that hold `access.toolSession.end`: the reader's key, the system admin, and a token of theirs with
     * access change and the role's powers. The table has a gap (`-`) for ending a tool session, since the world held
     * none when it was measured; each is asked now about a session another key opened.
     *
     * @var list<string>
     */
    private const array ENDS_TOOL_SESSIONS = ['reader', 'systemAdmin', 'token:accessChange+rolePowers'];

    /**
     * The askers of operations the API no longer has, each with why it was removed: their rows stay in the table
     * as it was measured, and they are neither asked nor compared, so no cell of theirs is allowed.
     *
     * @var array<string, string>
     */
    private const array REMOVED = [
        'listManagedEvents' => 'the admins\' own list of events was removed; its rows are read through listEvents',
        'field:managedEvent.payArrangement' => 'the admins\' own list of events was removed; its rows are read through listEvents',
        'field:managedEvent.taxClasses' => 'the admins\' own list of events was removed; its rows are read through listEvents',
    ];

    /**
     * The cells that stay `404:notFound` by name, though their caller is no starting role holding the key and no
     * relationship the operation is built in for: a member in good standing holds the directory's key for every
     * record (DIR-1), and asked for a person not listed, or one with no photo, is answered as the record is.
     *
     * @var array<string, list<string>>
     */
    private const array STAY_BY_NAME = [
        'readWebsiteDirectoryEntry' => ['rel:payer', 'rel:householdAdult', 'rel:householdUnder18'],
        'readWebsiteDirectoryPhoto' => ['rel:own', 'rel:payer', 'rel:householdAdult', 'rel:householdUnder18', 'goodStanding'],
    ];

    /**
     * The cells the table cannot decide: a relationship's caller outside the operation's `x-builtIn.for`, in a
     * row where a permitted caller is answered `404:notFound` by the record's own state, whose caller in the
     * world may also stand in a relationship of `for` to the record asked. Each was read with `MH_HOLDERS_ONLY`
     * and `MH_HOLDERS_DEBUG` (which prints the relationships the caller stands in to the path's person) and is
     * expected as written, with its reason.
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    private const array DECIDED = [
        'readEventRegistrationPhoto' => [
            'rel:own' => ['403:permissionMissing', 'the registrant asks for their own registration\'s photo, and teaches no class of it: no instructor'],
            'rel:guardian' => ['403:permissionMissing', 'a guardian asks for their child\'s registration, and teaches no class of it: no instructor'],
            'rel:child' => ['403:permissionMissing', 'a child asks for their guardian\'s registration, and teaches no class of it: no instructor'],
        ],
        'readPersonPhoto' => [
            'rel:payer' => ['403:permissionMissing', 'the payer of the person\'s household is not their guardian: payer and household alone'],
            'rel:householdAdult' => ['403:permissionMissing', 'an adult of the person\'s household is not their guardian: household alone'],
            'rel:householdUnder18' => ['403:permissionMissing', 'one under 18 of the household is the person\'s child, not their guardian: household and child alone'],
            'rel:child' => ['403:permissionMissing', 'a child asks for their guardian: child alone'],
        ],
        'readSignatureScan' => [
            'rel:payer' => ['403:permissionMissing', 'the signer\'s household payer is not their guardian: payer and household alone'],
            'rel:householdAdult' => ['403:permissionMissing', 'an adult of the signer\'s household is not their guardian: household alone'],
            'rel:householdUnder18' => ['403:permissionMissing', 'one under 18 of the household is the signer\'s child, not their guardian: household and child alone'],
            'rel:child' => ['403:permissionMissing', 'a child asks for their guardian\'s signature: child alone'],
        ],
        'readPersonPrivatePhoto' => [
            'rel:payer' => ['403:permissionMissing', 'the payer is neither the person nor their instructor: payer and household alone'],
            'rel:householdAdult' => ['403:permissionMissing', 'an adult of the household is neither the person nor their instructor'],
            'rel:householdUnder18' => ['403:permissionMissing', 'one under 18 of the household, the person\'s child, is neither the person nor their instructor'],
            'rel:child' => ['403:permissionMissing', 'a child is neither their guardian nor their guardian\'s instructor'],
            'rel:guardian' => ['403:permissionMissing', 'a guardian is neither the child nor their instructor: guardian is not of for'],
        ],
        'removeMembershipPerson' => [
            'rel:own' => ['403:permissionMissing', 'the caller pays the membership but asks about themselves: the person, judged as a first record (section 2), is their own, and own is not of for'],
            'rel:householdAdult' => ['403:permissionMissing', 'an adult of the household who does not pay the membership: household alone, to both records'],
            'rel:householdUnder18' => ['403:permissionMissing', 'one under 18 of the household who does not pay the membership: household and child alone'],
            'rel:child' => ['403:permissionMissing', 'one under 18 of the household who does not pay the membership: household and child alone'],
            'rel:student' => ['403:permissionMissing', 'an instructor asks about themselves on another\'s membership, which they do not pay: own alone'],
        ],
        'sendMembershipPersonSetUpLink' => [
            'rel:own' => ['403:permissionMissing', 'the caller pays the membership but asks about themselves: the person, judged as a first record (section 2), is their own, and own is not of for'],
            'rel:householdAdult' => ['403:permissionMissing', 'an adult of the household who does not pay the membership: household alone, to both records'],
            'rel:householdUnder18' => ['403:permissionMissing', 'one under 18 of the household who does not pay the membership: household and child alone'],
            'rel:child' => ['403:permissionMissing', 'one under 18 of the household who does not pay the membership: household and child alone'],
            'rel:student' => ['403:permissionMissing', 'an instructor asks about themselves on another\'s membership, which they do not pay: own alone'],
        ],
        'revokePersonalToken' => [
            'rel:payer' => ['403:permissionMissing', 'the household payer asks for another person\'s token: payer and household alone'],
            'rel:householdAdult' => ['403:permissionMissing', 'an adult of the household asks for another person\'s token: household alone'],
            'rel:householdUnder18' => ['403:permissionMissing', 'one under 18 of the household asks for another person\'s token: household and child alone'],
            'rel:guardian' => ['403:permissionMissing', 'a guardian asks for their child\'s token: guardian alone'],
            'rel:child' => ['403:permissionMissing', 'a child asks for their guardian\'s token: child alone'],
            'rel:student' => ['404:notFound', 'the instructor the world makes asks about their own person and token, so stands in own, which is of for: permitted, answered by the token\'s own state'],
        ],
    ];

    /**
     * The cells the code answers otherwise than the table passed through the rule, where the rule misjudges them,
     * each by asker and caller with the table's answer as the rule leaves it, the answer now and the reason, for
     * the landing's reading.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const array ANSWERED_OTHERWISE_BY_NAME = [
        'setCourseTaxClass token:moneyChange+rolePowers' => ['404:notFound', '403:permissionMissing', 'allowed: the operation also asks events.course.view (x-alsoAsks), the course\'s read, which a token narrowed to Money does not hold, so it is refused naming that key before the course is judged (the design\'s section 5, a condition split with the caller first); rule (a) reads only the system admin\'s powers'],
        'changePersonDateOfBirth rel:own' => ['403:permissionMissing', '412:changedSinceRead', 'PRM-10: a person gives their own date of birth once, on their profile; the caller is permitted and is answered for the tag the table sends, as the roles that hold the permission are'],
        'changePersonDateOfBirth rel:student' => ['403:permissionMissing', '412:changedSinceRead', 'PRM-10: a person gives their own date of birth once, on their profile; the caller is permitted and is answered for the tag the table sends, as the roles that hold the permission are'],
        'changePersonDateOfBirth token:membersChange' => ['403:scopeExcludes', '403:permissionMissing', 'PRM-10: giving one\'s own date of birth is a member\'s own act, so a token narrowed to member changes reaches the operation and is refused for the permission; it is refused either way'],
        'listPersonCertificationHoldings notLive' => ['403:permissionMissing', '403:secondFactorNeeded', 'allowed: the board member\'s role holds certifications.certificationHolding.view, so a caller whose powers are not live is refused for want of a second factor, for a record and for none (the design\'s sections 1 and 6), a refusal for a refusal'],
    ];

    /**
     * What the rule of section 9 does to the table, counted, as the design and the brief count it on the table
     * as it stands: every `404:notFound` cell, the cells that stay by (a), by (b) and by name, the cells decided by
     * name, and the cells that become `403:permissionMissing`. The rows of {@see self::SWITCHED_OFF} are not counted;
     * with them the counts are: notFound cells 3567, notFound rows 246, stay by name 8, stay rows 23, become 403 3454.
     *
     * @var array<string, int>
     */
    private const array COUNTS = [
        'notFound cells' => 3509, 'notFound rows' => 242, 'stay by (a)' => 67, 'stay by (b)' => 8, 'stay by name' => 0, 'stay rows' => 22,
        'decided cells' => 32, 'decided rows' => 7, 'become 403' => 3402, 'pairs become 403' => 6,
    ];

    /**
     * The operations the table never measured that preview another, each with the operation it previews by its id
     * (SVC-2, PAY-16): asked as that one asks, so each caller is permitted or refused by the two alike.
     *
     * @var array<string, string>
     */
    private const array PREVIEWS = ['previewItemAssignment' => 'assignItem'];

    /**
     * The cells registering a family moves, by asker and caller, with the answer now (the design of registering a
     * family, sections 3 and 4): `events.eventRegistration.mine.create` is given through `payer` and `householdAdult`,
     * so these callers pass the permission, and their body, which names the path's person among `attendeeIds`, is
     * refused by name as the person's own and their guardian's is. Their cells stay `404:notFound` by (b), and
     * {@see self::COUNTS} counts them so.
     *
     * @var array<string, string>
     */
    private const array GIVEN_REGISTERING = [
        'registerForEvent rel:payer' => '422:unknownReference',
        'registerForEvent rel:householdAdult' => '422:unknownReference',
    ];

    /** @var array<string, int> What the rule did to the table when it was read, counted as {@see self::COUNTS}. */
    private array $counted = [];

    /** @var array<string, array<string, string>> The rows the code answered when last asked, by asker and caller. */
    private array $measuredRows = [];

    public function test_the_rule_moves_the_cells_the_design_counts(): void
    {
        $this->table();

        $this->assertSame(self::COUNTS, $this->counted, 'The table, the contract or the starting roles moved: the rule of section 9 now counts '.json_encode($this->counted).'.');
    }

    public function test_every_caller_is_answered_by_every_asker_as_the_table_of_holders_says(): void
    {
        $table = $this->table()['rows'];
        $unexplained = [];
        $report = [];
        foreach ($this->differences() as $cell) {
            $rule = $this->allowedBy($cell, $table);
            $line = $cell['asker'].' | '.$cell['caller'].' | '.$cell['table'].' | '.$cell['now'];
            $report[] = $line.' | '.($rule ?? 'not allowed');
            if ($rule === null) {
                $unexplained[] = $line;
            }
        }
        $path = getenv('MH_HOLDERS_REPORT');
        if (is_string($path) && $path !== '') {
            file_put_contents($path, implode("\n", $report)."\n");
        }

        $this->assertSame([], $unexplained, 'Each cell that differs from the table of holders and that no rule of the design allows: asker | caller | table | now.');
        $this->assertSame([], $this->previewsAnsweredOtherwise(), 'Each caller a preview permits or refuses otherwise than the operation it previews: preview | caller | previewed | now.');
    }

    /**
     * Ask the code again, keeping the rows it answered for the previews' rule.
     *
     * @return array{rows: array<string, array<string, string>>, pairs: list<array{0: string, 1: string, 2: string}>, operations: array<string, string>}
     */
    #[\Override]
    protected function measure(): array
    {
        $measured = parent::measure();
        $this->measuredRows = $measured['rows'];

        return $measured;
    }

    /**
     * Each caller of a preview of {@see self::PREVIEWS} whose cell differs, as permitted or refused, from the same
     * caller's cell of the operation it previews, as `preview | caller | previewed | now`. Asked of some askers alone
     * (`MH_HOLDERS_ONLY`), a pair of which one was not asked is passed over.
     *
     * @return list<string>
     */
    private function previewsAnsweredOtherwise(): array
    {
        $differ = [];
        foreach (self::PREVIEWS as $preview => $previewed) {
            if (! isset($this->measuredRows[$preview], $this->measuredRows[$previewed])) {
                if (getenv('MH_HOLDERS_ONLY') === false) {
                    $differ[] = $preview.' | - | '.$previewed.' | not both asked';
                }

                continue;
            }
            foreach ($this->measuredRows[$previewed] as $caller => $cell) {
                $now = $this->measuredRows[$preview][$caller] ?? '-';
                if (self::permittedOrRefused($cell) !== self::permittedOrRefused($now)) {
                    $differ[] = $preview.' | '.$caller.' | '.$cell.' | '.$now;
                }
            }
        }

        return $differ;
    }

    /**
     * A cell as the previews' rule reads it: a refusal before the body (401 or 403) by its status and code, a caller
     * not made as `-`, and anything else, a success or what the body made of the call, as permitted.
     *
     * @param  string  $cell  The cell.
     */
    private static function permittedOrRefused(string $cell): string
    {
        return $cell === '-' || preg_match('/^40[13]/', $cell) === 1 ? $cell : 'permitted';
    }

    /**
     * The bodies of the code now: those of the operations whose body changed replace the table's.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    protected function bodies(): array
    {
        $bodies = parent::bodies();
        // The one added is named in the body under the name its path's value had, and the table's world chose
        // the same record for both of addGuardian's people, so it is asked so again.
        $bodies['addGuardian'] = ['guardianPersonId' => '@personId'];
        $bodies['addCourseInstructor'] = ['personId' => '@personId'];
        $bodies['pointCheckInTablet'] = ['hardwareId' => '@hardwareId'];
        $bodies['tieChatAccount'] = ['pluginId' => '@pluginId', 'account' => 'Holders account'];
        // Each half of an operation that became two takes the body of its half, without the field that chose it.
        $bodies['acceptMembershipInvitation'] = ['dateOfBirth' => '1990-01-01'];
        unset($bodies['declineMembershipInvitation'], $bodies['enablePlugin'], $bodies['disablePlugin']);
        // A role and a certification hold a list of permissions where they held levels.
        $bodies['createRole'] = ['name' => 'Role A', 'permissions' => ['members.person.view', 'members.person.edit', 'money.invoice.view', 'messages.broadcast.edit', 'members.person.changeSignInAddress']];
        $bodies['setCertificationPermissions'] = ['permissions' => self::MEMBERS_VIEW_EVENTS_EDIT, 'within' => 'course'];
        $bodies['previewCertificationPermissions'] = ['permissions' => self::MEMBERS_VIEW_EVENTS_EDIT, 'within' => 'course'];

        return $bodies;
    }

    /**
     * The table as it was written, each `404:notFound` cell passed through the rule of the refusal codes' design
     * (section 9, SEC-10): it stays where its caller is permitted, and is otherwise expected `403:permissionMissing`.
     * Permitted is read from the table's column, the contract and the starting roles, never from the code's
     * answers: (a) a starting role whose list holds the operation's `x-permission`, the system admin where that is
     * a key a role can be given, or a token of the system admin's with the role's powers where the system admin is
     * permitted; (b) a relationship named in the operation's `x-builtIn.for`, never one of `forEach` alone. A
     * field's or an include's row follows the operation it reads, and the rows of {@see self::REMOVED} are left out. The cells of {@see self::STAY_BY_NAME} stay,
     * and those of {@see self::DECIDED} are expected as written there. A pair's cell is permitted where one of
     * its relationships is of `for`.
     *
     * @return array{rows: array<string, array<string, string>>, pairs: array<string, string>}
     */
    #[\Override]
    protected function table(): array
    {
        $table = parent::table();
        $table['rows'] = array_diff_key($table['rows'], self::REMOVED);
        $contract = (array) json_decode((string) file_get_contents(dirname(base_path()).'/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $operations = self::operationsOf($contract);
        $readBy = [];
        foreach ((new HolderAskers($contract, $this->bodies()))->all() as $asker) {
            $readBy[$asker->name] = $asker->operationId;
        }
        $roles = [];
        foreach (StartingRoles::all() as $role) {
            $roles[(string) StartingRoles::keyOf($role->name)] = array_map(static fn (Permission $permission): string => $permission->value, $role->permissions);
        }
        $catalogue = (array) $contract['x-catalogues']['permissions'];
        $givable = static fn (?string $key): bool => $key !== null && is_array($catalogue[$key] ?? null) && ! (bool) ($catalogue[$key]['builtIn'] ?? false);
        $counted = array_fill_keys(array_keys(self::COUNTS), 0);
        $rows = ['notFound' => [], 'stay' => [], 'decided' => []];
        foreach ($table['rows'] as $asker => $cells) {
            $operationId = $readBy[$asker] ?? explode('#', $asker, 2)[0];
            if (in_array($operationId, self::SWITCHED_OFF, true)) {
                continue;
            }
            $operation = $operations[$operationId] ?? throw new \LogicException('The table\'s asker '.$asker.' names no operation of the contract.');
            $key = isset($operation['x-permission']) ? (string) $operation['x-permission'] : null;
            $for = (array) ($operation['x-builtIn']['for'] ?? []);
            foreach ($cells as $column => $cell) {
                if ($cell !== '404:notFound') {
                    continue;
                }
                $counted['notFound cells']++;
                $rows['notFound'][$asker] = true;
                if (isset(self::DECIDED[$operationId][$column])) {
                    $counted['decided cells']++;
                    $rows['decided'][$asker] = true;
                    $table['rows'][$asker][$column] = self::DECIDED[$operationId][$column][0];

                    continue;
                }
                $holder = str_starts_with($column, 'token:') && str_ends_with($column, '+rolePowers') ? 'systemAdmin' : $column;
                $byRole = isset($roles[$holder]) && $key !== null && ($holder === 'systemAdmin' ? $givable($key) : in_array($key, $roles[$holder], true));
                $byRelationship = str_starts_with($column, 'rel:') && in_array(substr($column, 4), $for, true);
                $byName = in_array($column, self::STAY_BY_NAME[$operationId] ?? [], true);
                if ($byRole || $byRelationship || $byName) {
                    $counted[$byRole ? 'stay by (a)' : ($byRelationship ? 'stay by (b)' : 'stay by name')]++;
                    $rows['stay'][$asker] = true;

                    continue;
                }
                $counted['become 403']++;
                $table['rows'][$asker][$column] = '403:permissionMissing';
            }
        }
        foreach ($table['pairs'] as $pair => $cell) {
            [$asker, $callers] = explode(' ', $pair, 2);
            $relationships = array_map(static fn (string $one): string => explode('@', $one, 2)[0], explode('+', $callers));
            $for = (array) ($operations[$readBy[$asker] ?? $asker]['x-builtIn']['for'] ?? []);
            if ($cell === '404:notFound' && array_intersect($relationships, $for) === []) {
                $counted['pairs become 403']++;
                $table['pairs'][$pair] = '403:permissionMissing';
            }
        }
        $counted['notFound rows'] = count($rows['notFound']);
        $counted['stay rows'] = count($rows['stay']);
        $counted['decided rows'] = count($rows['decided']);
        $this->counted = $counted;

        return $table;
    }

    /**
     * Each operation of the contract by its id.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @return array<string, array<string, mixed>>
     */
    private static function operationsOf(array $contract): array
    {
        $found = [];
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (is_array($operation) && isset($operation['operationId'])) {
                    $found[(string) $operation['operationId']] = $operation;
                }
            }
        }

        return $found;
    }

    /**
     * The rule of the design that allows a cell to differ, or null where none does.
     *
     * @param  array{asker: string, operation: string, caller: string, table: string, now: string}  $cell  The cell that differs.
     * @param  array<string, array<string, string>>  $table  The table's rows, by asker and caller.
     */
    private function allowedBy(array $cell, array $table): ?string
    {
        if (in_array($cell['operation'], self::SWITCHED_OFF, true)) {
            return 'DIR-1 to DIR-5: the website directory is switched off, so its operations are not asked';
        }
        if (in_array($cell['operation'], self::SCOPE_EXCLUDES, true) && preg_match('/^token:\w+$/', $cell['caller']) === 1 && $cell['now'] === '403:scopeExcludes') {
            return 'design 9: sixteen operations refuse a narrowed token without the admin work at its scope';
        }
        if (isset(self::SCOPE_MOVES[$cell['operation']])) {
            [$from, $to] = self::SCOPE_MOVES[$cell['operation']];
            if ($cell['caller'] === 'token:'.$from.'Change+rolePowers' && $cell['now'] === '403:scopeExcludes') {
                return 'design 9: the scope moves with its resource, so the token of '.$from.' is refused by its scope';
            }
            if ($cell['caller'] === 'token:'.$to.'Change+rolePowers' && $cell['table'] === '403:scopeExcludes' && $cell['now'] === ($table[$cell['asker']]['token:'.$from.'Change+rolePowers'] ?? null)) {
                return 'design 9: the scope moves with its resource, so the token of '.$to.' answers as the token of '.$from.' did';
            }
        }
        $relationship = str_starts_with($cell['caller'], 'rel:') ? substr($cell['caller'], 4) : null;
        if ($relationship !== null && $cell['now'] === '-' && in_array($relationship, self::ADDED_BY_BODY[$cell['asker']] ?? [], true)) {
            return 'design 3 and the ruling on review S5: the one added moved from the path to the body, so no caller is made through it';
        }

        if ($cell['asker'] === 'endToolSession' && $cell['table'] === '-') {
            $holds = in_array($cell['caller'], self::ENDS_TOOL_SESSIONS, true);
            if ($holds ? $cell['now'] === '404:notFound' : preg_match('/^403:/', $cell['now']) === 1) {
                return $holds
                    ? 'SEC-10, a gap of the measuring: the samples now hold tool sessions, and a holder of access.toolSession.end asking to end one another key opened is answered as an id of none'
                    : 'SEC-10, a gap of the measuring: the samples now hold tool sessions, and a caller without access.toolSession.end is refused for the permission or the token\'s scope';
            }
        }
        if ($cell['asker'] === 'pointCheckInTablet' && $cell['caller'] === 'rel:instructor' && $cell['table'] === '-' && $cell['now'] === '200') {
            return 'HW-11, an instructor of a class points a tablet at their own class: the table made no such caller while the tablet was in the path, a gap of the measuring';
        }
        if ($cell['asker'] === 'setItemTaxClass' && $cell['caller'] === 'token:moneyChange+rolePowers' && $cell['table'] === '200' && $cell['now'] === '412:changedSinceRead') {
            return 'design 8, three resources move between areas: the item moved to Members, and the tool reads the tag as another caller than the one that writes';
        }
        if ($cell['asker'] === 'listPersonReferrals' && in_array($cell['caller'], self::GIVEN_PERSON_REFERRALS, true) && $cell['table'] === '403:permissionMissing' && $cell['now'] === '200') {
            return 'PRM-3, package PO-R1: the six starting roles but the system admin read one person\'s referrals';
        }
        if (in_array($cell['asker'], self::PERSON_REFERRAL_FIELDS, true) && in_array($cell['caller'], self::GIVEN_PERSON_REFERRALS, true) && $cell['table'] === '403:permissionMissing' && $cell['now'] === 'shown') {
            return 'PRM-3, package PO-R1: a field of one person\'s referrals is shown with the permission that reads it';
        }
        $registering = self::GIVEN_REGISTERING[$cell['asker'].' '.$cell['caller']] ?? null;
        if ($registering !== null && $cell['table'] === '404:notFound' && $cell['now'] === $registering) {
            return 'registering a family, sections 3 and 4: the payer and an adult of the household register its people, and a body naming the path\'s person is refused as for the person';
        }
        $named = self::ANSWERED_OTHERWISE_BY_NAME[$cell['asker'].' '.$cell['caller']] ?? null;
        if ($named !== null && $named[0] === $cell['table'] && $named[1] === $cell['now']) {
            return $named[2];
        }
        if (in_array($cell['asker'], ['listPersonReferrals', ...self::PERSON_REFERRAL_FIELDS], true) && $cell['caller'] === 'notLive' && $cell['table'] === '403:permissionMissing' && $cell['now'] === '403:secondFactorNeeded') {
            return 'PRM-3, package PO-R1: a board member whose powers are not live is refused for want of a second factor, a refusal for a refusal';
        }

        return null;
    }
}
