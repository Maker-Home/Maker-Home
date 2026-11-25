<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Queues\ChangeQueueRequest;
use App\Http\Requests\Queues\ListQueueItemsRequest;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarningReferenceHolder;
use App\Services\InstructorPay\InstructorPayQueue;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Audit\AuditPathViolation;
use App\Support\People\PersonMerge;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who reads, approves and changes what instructors earned (docs/design.md INS-4, INS-5, PRM-2, SEC-10,
 * SEC-59, QUE-3): a person reads their own alone, another instructor of the class none of it, a role that
 * sees money everyone's, a key with that permission the list and nothing else, a personal token one's
 * own; the treasurer approves once and changes an amount with a reason, approved as it is made, their own
 * lines as anyone's, after a recent reauthentication; a treasurer's personal token reads their own lines
 * alone; the queue's item comes with a line and stays, approved, after its approval until the line is paid,
 * and is given only to a role that sees money; a line is never changed or removed; a merge moves the lines; and a page of lines costs as
 * many statements however long.
 */
final class InstructorEarningOperationsTest extends EarningsTestCase
{
    public function test_a_person_reads_their_own_lines_alone_and_another_instructor_of_the_class_none_of_theirs(): void
    {
        [$event, [$first, $second]] = $this->paidClass(2);
        [, $mine] = $this->signedIn(person: $first);

        $own = $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/instructorEarnings', headers: $mine)->assertStatus(200);
        $this->assertSame([$first->public_id], array_column(array_column((array) $own->json('items'), 'instructor'), 'id'));
        $this->assertStringContainsString('no-store', (string) $own->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/people/'.$second->public_id.'/instructorEarnings', headers: $mine)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/instructorEarnings', headers: $mine)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorEarnings?eventId='.$event->public_id, headers: $mine)->assertStatus(403);
        [, $member] = $this->signedIn(person: $this->member(null));
        $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/instructorEarnings', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $token] = $this->signedInWithPersonalToken(person: $first);
        $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/instructorEarnings', headers: $token)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/instructorEarnings', headers: $token)->assertStatus(403);
    }

    public function test_a_role_that_sees_money_lists_every_line_and_approves_none(): void
    {
        [$event, [$first]] = $this->paidClass(2);
        [, $viewer] = $this->signedIn([Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $line = $this->earningsOf($event)[$first->id][0];

        $this->callOperation('GET', '/api/v1/instructorEarnings?eventId='.$event->public_id.'&status=waiting', headers: $viewer)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperation('GET', '/api/v1/instructorEarnings?eventId='.$event->public_id.'&status=approved', headers: $viewer)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', '/api/v1/instructorEarnings?personId='.$first->public_id.'&eventId='.$event->public_id, headers: $viewer)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/instructorEarnings?colour=red', headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->approve($line, $viewer)->assertStatus(403);
        $this->setTo($line, 100, $viewer)->assertStatus(403);
        $this->assertFalse($this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->exists());
    }

    public function test_a_key_lists_with_the_view_permission_and_approves_nothing(): void
    {
        [$event, [$first]] = $this->paidClass(1);
        $made = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', ['name' => 'Pay reader '.$this->unknownId()->value, 'permissions' => [Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView->value], 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')], $this->holding(StartingRoles::SYSTEM_ADMIN))->assertStatus(201);
        $key = ['MH-Integration-Key' => (string) $made->json('key')];
        $line = $this->earningsOf($event)[$first->id][0];

        $this->callOperation('GET', '/api/v1/instructorEarnings?eventId='.$event->public_id, headers: $key)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->approve($line, $key)->assertStatus(403);
    }

    public function test_the_treasurer_approves_once_and_the_queue_item_stays_approved(): void
    {
        [$event, [$first]] = $this->paidClass(1);
        [$treasurer, $as] = $this->treasurer();
        $line = $this->earningsOf($event)[$first->id][0];
        $queue = $this->app->make(InstructorPayQueue::class);
        $this->assertNotNull($queue->find($line->publicId()), 'A line that waits is in the queue.');
        $this->assertSame($first->id, $queue->find($line->publicId())->person?->id);
        $count = $queue->count();

        $this->approve($line, $as)->assertStatus(200)->assertJsonPath('status', 'approved')->assertJsonPath('id', $line->public_id);
        $this->approve($line, $as)->assertStatus(200)->assertJsonPath('status', 'approved');

        $this->assertSame(1, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->count(), 'Approved once.');
        $this->assertSame($treasurer->id, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->sole()->approved_by_person_id);
        $stays = $queue->find($line->publicId());
        $this->assertSame('approved', $stays->instructorEarning?->status->value, 'It stays in the queue, approved, until it is paid.');
        $this->assertSame($count, $queue->count());
        $this->approve($this->unknown(), $as)->assertStatus(404);
    }

    public function test_approving_and_changing_ask_a_recent_reauthentication(): void
    {
        [$event, [$first]] = $this->paidClass(1);
        [, $as] = $this->treasurer();
        $line = $this->earningsOf($event)[$first->id][0];
        $this->reauthentications->given = false;

        $this->approve($line, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->setTo($line, 100, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->reauthentications->given = true;
        $this->assertFalse($this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->exists());
        $this->assertSame(1, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->count());
    }

    public function test_the_treasurer_sets_a_figure_as_one_correction_approved_as_it_is_made_and_a_repeat_makes_it_once(): void
    {
        [$event, [$first]] = $this->paidClass(1);
        [$treasurer, $as] = $this->treasurer();
        $line = $this->earningsOf($event)[$first->id][0];
        $key = 'change-'.$this->unknownId()->value;

        $made = $this->setTo($line, 3500, $as, $key)->assertStatus(201)
            ->assertJsonPath('type', 'correction')->assertJsonPath('amount.amount', -1500)->assertJsonPath('corrects', $line->public_id)
            ->assertJsonPath('reason', 'The second hour was cut short.')->assertJsonPath('facts', null)->assertJsonPath('status', 'approved');
        $again = $this->setTo($line, 3500, $as, $key)->assertStatus(201);

        $this->assertSame($made->json('id'), $again->json('id'));
        $this->assertSame(2, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->count(), 'Made once.');
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', '/api/v1/instructorEarnings/'.$line->public_id.'/correct', ['amount' => $this->amount(3500), 'reason' => 'The second hour was cut short.'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->freshKeyForEachWrite = true;
        $this->assertSame(2, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->count(), 'Without a key, nothing is written.');
        $correction = $this->stored(InstructorEarning::class)->where('public_id', $made->json('id'))->sole();
        $this->assertSame($treasurer->id, $correction->made_by_person_id);
        $this->assertSame([$first->id => 3500], $this->totalsOf($event));

        $same = $this->setTo($correction, 3500, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0)->assertJsonPath('status', 'approved')->assertJsonPath('reason', 'The second hour was cut short.');
        $this->assertNotSame($correction->public_id, $same->json('id'), 'A figure equal to the total is kept as set, as a line of nothing.');
        $this->assertSame(3, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->count());
        $below = $this->setTo($line, -1, $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertArrayHasKey('amount.amount', (array) $below->json('error.fields'), 'A figure below nothing is refused.');
        $this->callOperationFromRead('POST', '/api/v1/instructorEarnings/'.$line->public_id.'/correct', ['amount' => ['amount' => 100, 'currency' => 'EUR'], 'reason' => 'Other money.'], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', '/api/v1/instructorEarnings/'.$line->public_id.'/correct', ['amount' => $this->amount(100), 'reason' => 'Bonus.', 'approved' => false], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(400);
        $this->callOperationFromRead('POST', '/api/v1/instructorEarnings/'.$line->public_id.'/correct', ['amount' => $this->amount(100), 'reason' => ''], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(400);
        $this->assertSame(3, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->count());
    }

    public function test_a_treasurer_who_teaches_approves_and_changes_their_own_lines(): void
    {
        $treasurer = $this->people->withSignIn();
        [$event] = $this->paidClass(1, $treasurer);
        [, $as] = $this->treasurer($treasurer);
        $line = $this->earningsOf($event)[$treasurer->id][0];

        $this->approve($line, $as)->assertStatus(200)->assertJsonPath('status', 'approved');
        $this->setTo($line, 700, $as)->assertStatus(201)->assertJsonPath('instructor.id', $treasurer->public_id);
    }

    public function test_a_treasurers_personal_token_reads_the_lines_the_treasurer_reads(): void
    {
        [$event, [$first]] = $this->paidClass(1);
        $line = $this->earningsOf($event)[$first->id][0];
        [$treasurer] = $this->treasurer();
        [, $token] = $this->signedInWithPersonalToken(person: $treasurer);

        $this->callOperation('GET', '/api/v1/people/'.$treasurer->public_id.'/instructorEarnings', headers: $token)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/instructorEarnings', headers: $token)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/instructorEarnings?eventId='.$event->public_id, headers: $token)->assertStatus(200);

        $this->assertFalse($this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->exists());
        $this->assertSame(1, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->count());
    }

    public function test_the_queues_item_of_a_line_is_given_only_to_a_role_that_sees_money(): void
    {
        [$event, [$first]] = $this->paidClass(1);
        $line = $this->earningsOf($event)[$first->id][0];
        [$blind, $blindAs] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$seer, $seerAs] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [, $manager] = $this->signedIn([Permission::SystemQueueEdit, Permission::SystemQueueView]);
        $path = '/api/v1/queues/'.QueueKey::InstructorPay->value;
        $before = (array) $this->callOperation('GET', $path, headers: $manager)->assertStatus(200)->json('roleIds');
        $ours = array_values(array_map(strval(...), $this->stored(Role::class)->whereIn('id', $this->stored(RoleGrant::class)->whereIn('person_id', [$blind->id, $seer->id])->select('role_id'))->pluck('public_id')->all()));
        $this->assertCount(2, $ours);

        $this->callOperationFromRead('PATCH', $path, ['roleIds' => [...$before, ...$ours]], $manager)->assertStatus(200);
        $this->app->forgetInstance(ChangeQueueRequest::class);
        try {
            $this->assertTrue($this->queueNames($line, $seerAs), 'A role that sees money is given the item.');
            $this->assertFalse($this->queueNames($line, $blindAs), 'A role that sees names and no money is not.');
        } finally {
            $this->callOperationFromRead('PATCH', $path, ['roleIds' => $before], $manager)->assertStatus(200);
            $this->app->forgetInstance(ChangeQueueRequest::class);
        }
    }

    public function test_a_line_and_an_approval_are_never_changed_or_removed(): void
    {
        [$event, [$first]] = $this->paidClass(1);
        [, $as] = $this->treasurer();
        $line = $this->earningsOf($event)[$first->id][0];
        $this->approve($line, $as)->assertStatus(200);
        $approval = $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->sole();
        $writes = [
            'a line changed' => fn (): bool => $this->stored(InstructorEarning::class)->whereKey($line->id)->sole()->fill(['amount' => 1])->save(),
            'a line removed' => fn (): ?bool => $this->stored(InstructorEarning::class)->whereKey($line->id)->sole()->delete(),
            'an approval changed' => fn (): bool => $this->stored(InstructorEarningApproval::class)->whereKey($approval->id)->sole()->fill(['approved_by_person_id' => $first->id])->save(),
            'an approval removed' => fn (): ?bool => $this->stored(InstructorEarningApproval::class)->whereKey($approval->id)->sole()->delete(),
        ];

        foreach ($writes as $what => $write) {
            try {
                // Inside a transaction, where the audit path writes any record it lets through.
                DB::transaction($write);
                $this->fail("{$what}.");
            } catch (AuditPathViolation) {
            }
        }

        $this->assertSame(5000, $this->stored(InstructorEarning::class)->whereKey($line->id)->sole()->amount);
        $this->assertSame($approval->approved_by_person_id, $this->stored(InstructorEarningApproval::class)->whereKey($approval->id)->sole()->approved_by_person_id);
    }

    public function test_a_merge_moves_the_lines_and_the_approvals_to_the_person_kept(): void
    {
        [$event, [$first]] = $this->paidClass(1);
        [$treasurer, $as] = $this->treasurer();
        $line = $this->earningsOf($event)[$first->id][0];
        $this->approve($line, $as)->assertStatus(200);
        $kept = $this->people->person();
        $keptTreasurer = $this->people->person();

        DB::transaction(function () use ($first, $kept, $treasurer, $keptTreasurer): void {
            $holder = $this->app->make(InstructorEarningReferenceHolder::class);
            $holder->moveReferences(new PersonMerge($first, $kept, null));
            $holder->moveReferences(new PersonMerge($treasurer, $keptTreasurer, null));
        });

        $this->assertSame($kept->id, $this->stored(InstructorEarning::class)->whereKey($line->id)->sole()->person_id);
        $this->assertSame($keptTreasurer->id, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->sole()->approved_by_person_id);
    }

    public function test_a_page_of_ten_lines_is_read_in_as_many_statements_as_a_page_of_two(): void
    {
        $two = [];
        $ten = [];
        foreach ([1, 2, 3, 4, 5] as $index) {
            [$event] = $this->paidClass(2);
            $lines = array_values($this->stored(InstructorEarning::class)->where('event_id', $event->id)->orderBy('id')->get()->all());
            array_push($ten, ...$lines);
            if ($index === 1) {
                $two = $lines;
            }
        }
        $answers = $this->app->make(InstructorEarningAnswers::class);
        $answers->of($two);

        $this->assertSame($this->statementsOf(static fn (): array => $answers->of($two)), $this->statementsOf(static fn (): array => $answers->of($ten)));
    }

    /**
     * A class paid a flat fee of 5000 for the class, taught by some people in equal parts, its attendance submitted.
     *
     * @param  int  $teachers  How many teach it.
     * @param  ?Person  $one  One who teaches it; new people for the rest.
     * @return array{0: Event, 1: list<Person>}
     */
    private function paidClass(int $teachers, ?Person $one = null): array
    {
        $event = $this->aClass();
        $people = $one === null ? [] : [$one];
        while (count($people) < $teachers) {
            $people[] = $this->people->withSignIn();
        }
        $this->teach($event, $people);
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $this->submitLast($event, $people[0]);

        return [$event, $this->teachingOrder($event)];
    }

    /**
     * Approve a line.
     *
     * @param  InstructorEarning  $line  The line.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function approve(InstructorEarning $line, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/instructorEarnings/'.$line->public_id.'/approve', headers: $as);
    }

    /**
     * Whether a line is among the items of the instructor pay queue a caller is given, every page read.
     *
     * @param  InstructorEarning  $line  The line.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function queueNames(InstructorEarning $line, array $as): bool
    {
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/queues/'.QueueKey::InstructorPay->value.'/items?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $this->app->forgetInstance(ListQueueItemsRequest::class);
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
    private function unknown(): InstructorEarning
    {
        return new InstructorEarning(['public_id' => $this->unknownId()->value]);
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
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }
}
