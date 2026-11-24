<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use PHPUnit\Framework\Attributes\Group;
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
 *   is refused for want of a second factor where it was refused for want of the permission.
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
     * The rule of the design that allows a cell to differ, or null where none does.
     *
     * @param  array{asker: string, operation: string, caller: string, table: string, now: string}  $cell  The cell that differs.
     * @param  array<string, array<string, string>>  $table  The table's rows, by asker and caller.
     */
    private function allowedBy(array $cell, array $table): ?string
    {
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
        if (in_array($cell['asker'], ['listPersonReferrals', ...self::PERSON_REFERRAL_FIELDS], true) && $cell['caller'] === 'notLive' && $cell['table'] === '403:permissionMissing' && $cell['now'] === '403:secondFactorNeeded') {
            return 'PRM-3, package PO-R1: a board member whose powers are not live is refused for want of a second factor, a refusal for a refusal';
        }

        return null;
    }
}
