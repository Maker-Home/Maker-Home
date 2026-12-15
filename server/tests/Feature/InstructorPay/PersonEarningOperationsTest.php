<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Tasks\ChangeTaskListRequest;
use App\Http\Requests\Tasks\ListTasksRequest;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\PersonEarningApproval;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\InstructorPayTaskList;
use App\Services\InstructorPay\PersonEarningResources;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Audit\AuditPathViolation;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who reads, approves and changes what instructors earned (docs/design.md INS-4, INS-5, PRM-2, SEC-10,
 * SEC-59, QUE-3): a person reads their own alone, another instructor of the class none of it, a role that
 * sees money everyone's, a key with that permission the list and nothing else, a personal token one's own;
 * the treasurer approves once and changes an amount with a reason, approved as it is made, their own lines as
 * anyone's, after a recent reauthentication; a treasurer's personal token reads their own lines alone; the
 * task list's item comes with a line and stays, approved, after its approval until the line is paid, and is given
 * only to a role that sees money; a line is never changed or removed; and a page of lines costs as many
 * statements however long.
 */
final class PersonEarningOperationsTest extends EarningsTestCase
{
    public function test_a_person_reads_their_own_lines_alone_and_another_instructor_of_the_class_none_of_theirs(): void
    {
        [$session, [$first, $second]] = $this->paidClass(2);
        [, $mine] = $this->signedIn(person: $first);

        $own = $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/personEarnings', headers: $mine)->assertStatus(200);
        $this->assertSame([$first->public_id], array_column(array_column((array) $own->json('items'), 'person'), 'id'));
        $this->assertStringContainsString('no-store', (string) $own->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/people/'.$second->public_id.'/personEarnings', headers: $mine)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/personEarnings', headers: $mine)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/personEarnings?sessionId='.$session->public_id, headers: $mine)->assertStatus(403);
        [, $member] = $this->signedIn(person: $this->member(null));
        $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/personEarnings', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $token] = $this->signedInWithPersonalToken(person: $first);
        $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/personEarnings', headers: $token)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/personEarnings', headers: $token)->assertStatus(403);
    }

    public function test_a_role_that_sees_money_lists_every_line_and_approves_none(): void
    {
        [$session, [$first]] = $this->paidClass(2);
        [, $viewer] = $this->signedIn([Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $line = $this->earningsOf($session)[$first->id][0];

        $this->callOperation('GET', '/api/v1/personEarnings?sessionId='.$session->public_id.'&status=waiting', headers: $viewer)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperation('GET', '/api/v1/personEarnings?sessionId='.$session->public_id.'&status=approved', headers: $viewer)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', '/api/v1/personEarnings?personId='.$first->public_id.'&sessionId='.$session->public_id, headers: $viewer)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/personEarnings?colour=red', headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->approve($line, $viewer)->assertStatus(403);
        $this->setTo($line, 100, $viewer)->assertStatus(403);
        $this->assertFalse($this->stored(PersonEarningApproval::class)->where('person_earning_id', $line->id)->exists());
    }

    public function test_a_key_lists_with_the_view_permission_and_approves_nothing(): void
    {
        [$session, [$first]] = $this->paidClass(1);
        $made = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', ['name' => 'Pay reader '.$this->unknownId()->value, 'permissions' => [Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView->value], 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')], $this->holding(StartingRoles::SYSTEM_ADMIN))->assertStatus(201);
        $key = ['MH-Integration-Key' => (string) $made->json('key')];
        $line = $this->earningsOf($session)[$first->id][0];

        $this->callOperation('GET', '/api/v1/personEarnings?sessionId='.$session->public_id, headers: $key)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->approve($line, $key)->assertStatus(403);
    }

    public function test_the_treasurer_approves_once_and_the_task_stays_approved(): void
    {
        [$session, [$first]] = $this->paidClass(1);
        [$treasurer, $as] = $this->treasurer();
        $line = $this->earningsOf($session)[$first->id][0];
        $taskList = $this->app->make(InstructorPayTaskList::class);
        $this->assertNotNull($taskList->find($line->publicId()), 'A line that waits is in the list.');
        $this->assertSame($first->id, $taskList->find($line->publicId())->person?->id);
        $count = $taskList->count();

        $this->approve($line, $as)->assertStatus(200)->assertJsonPath('status', 'approved')->assertJsonPath('id', $line->public_id);
        $this->approve($line, $as)->assertStatus(200)->assertJsonPath('status', 'approved');

        $this->assertSame(1, $this->stored(PersonEarningApproval::class)->where('person_earning_id', $line->id)->count(), 'Approved once.');
        $this->assertSame($treasurer->id, $this->stored(PersonEarningApproval::class)->where('person_earning_id', $line->id)->sole()->approved_by_person_id);
        $stays = $taskList->find($line->publicId());
        $this->assertSame('approved', $stays->personEarning?->status->value, 'It stays in the list, approved, until it is paid.');
        $this->assertSame($count, $taskList->count());
        $this->approve($this->unknown(), $as)->assertStatus(404);
    }

    public function test_approving_and_changing_ask_a_recent_reauthentication(): void
    {
        [$session, [$first]] = $this->paidClass(1);
        [, $as] = $this->treasurer();
        $line = $this->earningsOf($session)[$first->id][0];
        $this->reauthentications->given = false;

        $this->approve($line, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->setTo($line, 100, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->reauthentications->given = true;
        $this->assertFalse($this->stored(PersonEarningApproval::class)->where('person_earning_id', $line->id)->exists());
        $this->assertSame(1, $this->stored(PersonEarning::class)->where('session_id', $session->id)->count());
    }

    public function test_the_treasurer_sets_a_figure_as_one_correction_approved_as_it_is_made_and_a_repeat_makes_it_once(): void
    {
        [$session, [$first]] = $this->paidClass(1);
        [$treasurer, $as] = $this->treasurer();
        $line = $this->earningsOf($session)[$first->id][0];
        $key = 'change-'.$this->unknownId()->value;

        $made = $this->setTo($line, 3500, $as, $key)->assertStatus(201)
            ->assertJsonPath('type', 'correction')->assertJsonPath('amount.amount', -1500)->assertJsonPath('corrects', $line->public_id)
            ->assertJsonPath('reason', 'The second hour was cut short.')->assertJsonPath('details', null)->assertJsonPath('status', 'approved');
        $again = $this->setTo($line, 3500, $as, $key)->assertStatus(201);

        $this->assertSame($made->json('id'), $again->json('id'));
        $this->assertSame(2, $this->stored(PersonEarning::class)->where('session_id', $session->id)->count(), 'Made once.');
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', '/api/v1/personEarnings/'.$line->public_id.'/correct', ['amount' => $this->amount(3500), 'reason' => 'The second hour was cut short.'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->freshKeyForEachWrite = true;
        $this->assertSame(2, $this->stored(PersonEarning::class)->where('session_id', $session->id)->count(), 'Without a key, nothing is written.');
        $correction = $this->stored(PersonEarning::class)->where('public_id', $made->json('id'))->sole();
        $this->assertSame($treasurer->id, $correction->made_by_person_id);
        $this->assertSame([$first->id => 3500], $this->totalsOf($session));

        $same = $this->setTo($correction, 3500, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0)->assertJsonPath('status', 'approved')->assertJsonPath('reason', 'The second hour was cut short.');
        $this->assertNotSame($correction->public_id, $same->json('id'), 'A figure equal to the total is kept as set, as a line of nothing.');
        $this->assertSame(3, $this->stored(PersonEarning::class)->where('session_id', $session->id)->count());
        $below = $this->setTo($line, -1, $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertArrayHasKey('amount.amount', (array) $below->json('error.fields'), 'A figure below nothing is refused.');
        $this->callOperationFromRead('POST', '/api/v1/personEarnings/'.$line->public_id.'/correct', ['amount' => ['amount' => 100, 'currency' => 'EUR'], 'reason' => 'Other money.'], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('POST', '/api/v1/personEarnings/'.$line->public_id.'/correct', ['amount' => $this->amount(100), 'reason' => 'Bonus.', 'approved' => false], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(400);
        $this->callOperationFromRead('POST', '/api/v1/personEarnings/'.$line->public_id.'/correct', ['amount' => $this->amount(100), 'reason' => ''], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(400);
        $this->assertSame(3, $this->stored(PersonEarning::class)->where('session_id', $session->id)->count());
    }

    public function test_a_treasurer_who_teaches_approves_and_changes_their_own_lines(): void
    {
        $treasurer = $this->people->withSignIn();
        [$session] = $this->paidClass(1, $treasurer);
        [, $as] = $this->treasurer($treasurer);
        $line = $this->earningsOf($session)[$treasurer->id][0];

        $this->approve($line, $as)->assertStatus(200)->assertJsonPath('status', 'approved');
        $this->setTo($line, 700, $as)->assertStatus(201)->assertJsonPath('person.id', $treasurer->public_id);
    }

    public function test_a_treasurers_personal_token_reads_the_lines_the_treasurer_reads(): void
    {
        [$session, [$first]] = $this->paidClass(1);
        $line = $this->earningsOf($session)[$first->id][0];
        [$treasurer] = $this->treasurer();
        [, $token] = $this->signedInWithPersonalToken(person: $treasurer);

        $this->callOperation('GET', '/api/v1/people/'.$treasurer->public_id.'/personEarnings', headers: $token)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/personEarnings', headers: $token)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/personEarnings?sessionId='.$session->public_id, headers: $token)->assertStatus(200);

        $this->assertFalse($this->stored(PersonEarningApproval::class)->where('person_earning_id', $line->id)->exists());
        $this->assertSame(1, $this->stored(PersonEarning::class)->where('session_id', $session->id)->count());
    }

    public function test_the_task_lists_item_of_a_line_is_given_only_to_a_role_that_sees_money(): void
    {
        [$session, [$first]] = $this->paidClass(1);
        $line = $this->earningsOf($session)[$first->id][0];
        [$blind, $blindAs] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [$seer, $seerAs] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);
        [, $manager] = $this->signedIn([Permission::SystemTaskListEdit, Permission::SystemTaskListView]);
        $path = '/api/v1/taskLists/'.TaskListKey::InstructorPay->value;
        $before = (array) $this->callOperation('GET', $path, headers: $manager)->assertStatus(200)->json('roleIds');
        $ours = array_values(array_map(strval(...), $this->stored(Role::class)->whereIn('id', $this->stored(RoleGrant::class)->whereIn('person_id', [$blind->id, $seer->id])->select('role_id'))->pluck('public_id')->all()));
        $this->assertCount(2, $ours);

        $this->callOperationFromRead('PATCH', $path, ['roleIds' => [...$before, ...$ours]], $manager)->assertStatus(200);
        $this->app->forgetInstance(ChangeTaskListRequest::class);
        try {
            $this->assertTrue($this->taskListNames($line, $seerAs), 'A role that sees money is given the item.');
            $this->assertFalse($this->taskListNames($line, $blindAs), 'A role that sees names and no money is not.');
        } finally {
            $this->callOperationFromRead('PATCH', $path, ['roleIds' => $before], $manager)->assertStatus(200);
            $this->app->forgetInstance(ChangeTaskListRequest::class);
        }
    }

    public function test_a_line_and_an_approval_are_never_changed_or_removed(): void
    {
        [$session, [$first]] = $this->paidClass(1);
        [, $as] = $this->treasurer();
        $line = $this->earningsOf($session)[$first->id][0];
        $this->approve($line, $as)->assertStatus(200);
        $approval = $this->stored(PersonEarningApproval::class)->where('person_earning_id', $line->id)->sole();
        $writes = [
            'a line changed' => fn (): bool => $this->stored(PersonEarning::class)->whereKey($line->id)->sole()->fill(['amount' => 1])->save(),
            'a line removed' => fn (): ?bool => $this->stored(PersonEarning::class)->whereKey($line->id)->sole()->delete(),
            'an approval changed' => fn (): bool => $this->stored(PersonEarningApproval::class)->whereKey($approval->id)->sole()->fill(['approved_by_person_id' => $first->id])->save(),
            'an approval removed' => fn (): ?bool => $this->stored(PersonEarningApproval::class)->whereKey($approval->id)->sole()->delete(),
        ];

        foreach ($writes as $what => $write) {
            try {
                // Inside a transaction, where the audit path writes any record it lets through.
                DB::transaction($write);
                $this->fail("{$what}.");
            } catch (AuditPathViolation) {
            }
        }

        $this->assertSame(5000, $this->stored(PersonEarning::class)->whereKey($line->id)->sole()->amount);
        $this->assertSame($approval->approved_by_person_id, $this->stored(PersonEarningApproval::class)->whereKey($approval->id)->sole()->approved_by_person_id);
    }

    public function test_a_page_of_ten_lines_is_read_in_as_many_statements_as_a_page_of_two(): void
    {
        $two = [];
        $ten = [];
        foreach ([1, 2, 3, 4, 5] as $index) {
            [$session] = $this->paidClass(2);
            $lines = array_values($this->stored(PersonEarning::class)->where('session_id', $session->id)->orderBy('id')->get()->all());
            array_push($ten, ...$lines);
            if ($index === 1) {
                $two = $lines;
            }
        }
        $resources = $this->app->make(PersonEarningResources::class);
        $resources->of($two);

        $this->assertSame($this->statementsOf(static fn (): array => $resources->of($two)), $this->statementsOf(static fn (): array => $resources->of($ten)));
    }

    /**
     * A class paid a flat fee of 5000 for the class, taught by some people in equal parts, its attendance submitted.
     *
     * @param  int  $teachers  How many teach it.
     * @param  ?Person  $one  One who teaches it; new people for the rest.
     * @return array{0: Session, 1: list<Person>}
     */
    private function paidClass(int $teachers, ?Person $one = null): array
    {
        $session = $this->aClass();
        $people = $one === null ? [] : [$one];
        while (count($people) < $teachers) {
            $people[] = $this->people->withSignIn();
        }
        $this->teach($session, $people);
        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount(5000)]);
        $this->submitLast($session, $people[0]);

        return [$session, $this->teachingOrder($session)];
    }

    /**
     * Approve a line.
     *
     * @param  PersonEarning  $line  The line.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function approve(PersonEarning $line, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/personEarnings/'.$line->public_id.'/approve', headers: $as);
    }

    /**
     * Whether a line is among the items of the instructor pay task list a caller is given, every page read.
     *
     * @param  PersonEarning  $line  The line.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function taskListNames(PersonEarning $line, array $as): bool
    {
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/taskLists/'.TaskListKey::InstructorPay->value.'/tasks?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $this->app->forgetInstance(ListTasksRequest::class);
            foreach ((array) $page->json('items') as $item) {
                if ((((array) $item)['record']['id'] ?? null) === $line->public_id) {
                    return true;
                }
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return false;
    }

    /**
     * A line that is not on record, by an id that names nothing.
     */
    private function unknown(): PersonEarning
    {
        return new PersonEarning(['public_id' => $this->unknownId()->value]);
    }

    /**
     * A person who holds a starting role, with a live second factor, and the header that names them.
     *
     * @param  string  $name  The role's starting name.
     * @return array<string, string>
     */
    private function holding(string $name): array
    {
        $person = $this->people->withSignIn();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf($name))->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }
}
