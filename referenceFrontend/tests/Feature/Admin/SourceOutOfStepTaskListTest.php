<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;

/**
 * The tasks of the list Out of step with the source (docs/design.md MIG-42), with the client faked:
 * each says what the source should show of its person, with the two days paid through where both are
 * given, whose record at the source judges its person and what the hourly write of the roll last did,
 * and leads to its person's page and, for a person who may open memberships, to the membership's.
 */
final class SourceOutOfStepTaskListTest extends AdminTestCase
{
    private const string ITEMS = '/api/v1/taskLists/sourceOutOfStep/tasks';

    public function test_each_item_says_what_the_source_should_show_with_both_days_and_leads_to_the_person_and_the_membership(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::ITEMS, 200, self::page([
            self::item('ItemItemItemItemItem01', 'PersonPersonPerson0001', 'Active Example', ['membershipId' => 'MembershipMembership01', 'wanted' => 'inForce', 'sourcePaidThrough' => '2030-01-10', 'paidThroughHere' => '2030-02-10']),
            self::item('ItemItemItemItemItem02', 'PersonPersonPerson0002', 'Ended Example', ['membershipId' => 'MembershipMembership02', 'wanted' => 'notInForce', 'sourcePaidThrough' => null, 'paidThroughHere' => '2030-02-10']),
            self::item('ItemItemItemItemItem03', 'PersonPersonPerson0003', 'Added Example', ['membershipId' => 'MembershipMembership03', 'wanted' => 'added', 'sourcePaidThrough' => null, 'paidThroughHere' => null]),
        ]));

        $page = $this->get('/admin/taskLists/sourceOutOfStep')->assertOk();

        $page->assertSee('Out of step with the source');
        $page->assertSeeInOrder([
            'Active Example', 'Should be active at the source', 'Paid through here 10 Feb 2030; at the source 10 Jan 2030',
            'Ended Example', 'Should be ended at the source',
            'Added Example', 'Not at the source',
        ]);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'Paid through here'), 'The two days are said only where both are given.');
        $page->assertSee('href="http://localhost/admin/people/PersonPersonPerson0001"', false);
        $page->assertSee('href="http://localhost/admin/memberships/MembershipMembership01" data-testid="itemLeadsTo">The membership</a>', false);
        $this->assertSame(3, substr_count((string) $page->getContent(), 'data-testid="itemLeadsTo"'));
    }

    public function test_an_item_leads_to_no_membership_for_a_person_who_may_not_open_memberships(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::ITEMS, 200, self::page([
            self::item('ItemItemItemItemItem01', 'PersonPersonPerson0001', 'Active Example', ['membershipId' => 'MembershipMembership01', 'wanted' => 'inForce', 'sourcePaidThrough' => null, 'paidThroughHere' => null]),
        ]));

        $page = $this->get('/admin/taskLists/sourceOutOfStep')->assertOk();

        $page->assertSee('href="http://localhost/admin/people/PersonPersonPerson0001"', false);
        $page->assertDontSee('data-testid="itemLeadsTo"', false);
    }

    public function test_an_item_says_whose_record_judges_its_person_and_what_the_last_write_of_the_roll_did(): void
    {
        $this->holding();
        $this->api->respond('GET', self::ITEMS, 200, self::page([
            self::item('ItemItemItemItemItem01', 'PersonPersonPerson0001', 'Own Example', ['membershipId' => 'MembershipMembership01', 'wanted' => 'inForce', 'sourcePaidThrough' => null, 'paidThroughHere' => null, 'judgedBy' => 'person',
                'lastWrite' => ['outcome' => 'refused', 'wanted' => 'inForce', 'paidThrough' => '2030-02-10', 'detail' => 'The source answered that the record is locked.', 'at' => self::at('-2 hours')]]),
            self::item('ItemItemItemItemItem02', 'PersonPersonPerson0002', 'Household Example', ['membershipId' => 'MembershipMembership02', 'wanted' => 'notInForce', 'sourcePaidThrough' => null, 'paidThroughHere' => null, 'judgedBy' => 'household',
                'lastWrite' => ['outcome' => 'wouldWrite', 'wanted' => 'notInForce', 'paidThrough' => null, 'detail' => null, 'at' => self::at('-1 hour')]]),
            self::item('ItemItemItemItemItem03', 'PersonPersonPerson0003', 'Added Example', ['membershipId' => 'MembershipMembership03', 'wanted' => 'added', 'sourcePaidThrough' => null, 'paidThroughHere' => null]),
        ]));

        $page = $this->get('/admin/taskLists/sourceOutOfStep')->assertOk();

        $page->assertSeeInOrder([
            'Own Example', 'Judged by their own record at the source.', 'Last written', ': The source refused it. The source answered that the record is locked.',
            'Household Example', 'Judged by the household&#039;s record at the source.', 'Last written', ': Writing is off, so nothing was sent.',
            'Added Example',
        ], false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="itemSourceRollJudgedBy"'), 'A person judged by no record says none.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="itemSourceRollLastWrite"'));
    }

    /**
     * An item of the task list, about the person a membership billed here covers.
     *
     * @param  string  $id  The item's id.
     * @param  string  $personId  Its person's id.
     * @param  string  $name  Its person's name.
     * @param  array<string, mixed>  $roll  What the source should show, and the two days.
     * @return array<string, mixed>
     */
    private static function item(string $id, string $personId, string $name, array $roll): array
    {
        return [
            'id' => $id,
            'etag' => '"rb7ad1d9ee74a996e5d017cc24d1ad402"', 'taskListKey' => 'sourceOutOfStep', 'record' => ['type' => 'person', 'id' => $personId, 'etag' => '"r4260c90c2c0045d6e8f7504dd6d53b92"'], 'person' => ['id' => $personId, 'etag' => '"r4260c90c2c0045d6e8f7504dd6d53b92"', 'name' => $name],
            'since' => self::at('-1 day'), 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [], 'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null,
            'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null,
            // The hourly write of the roll has done nothing yet for the person, unless a test says what it did.
            'firstTerm' => null, 'sourceRoll' => ['judgedBy' => null, 'lastWrite' => null, ...$roll], 'unitToClear' => null,
        ];
    }
}
