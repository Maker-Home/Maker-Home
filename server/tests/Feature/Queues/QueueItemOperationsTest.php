<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\System\LogLevel;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\System\StoredLog;
use App\Support\ActedBy;
use App\Support\Queues\QueueSettingNames;
use App\Support\System\LogLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The operations listQueueItems, takeQueueItem, releaseQueueItem and addQueueItemNote (docs/design.md
 * QUE-2, P6): an item is in a queue because of a fact and leaves when the fact changes, with nothing
 * written by the queues part; a person takes an item so that nobody else works it, and the take falls
 * away when the item leaves; notes stay with the record the item is about. An item, like its queue, is
 * reached only through a role the queue is given to.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class QueueItemOperationsTest extends QueuesTestCase
{
    public function test_an_item_appears_because_of_its_fact_and_leaves_when_the_fact_changes_with_nothing_written_by_the_queues(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $grownUp = $this->people->person(30);
        $before = $this->ownRows();

        $minor = $this->minorWithoutGuardian();
        $withMinor = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']);
        $this->addGuardian($minor);
        $withGuardian = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']);

        $this->assertArrayHasKey($minor->public_id, $withMinor);
        $this->assertArrayNotHasKey($grownUp->public_id, $withMinor);
        $item = $withMinor[$minor->public_id];
        $this->assertSame('guardianMissing', $item['queueKey']);
        $this->assertSame(['type' => 'person', 'id' => $minor->public_id], ApiTestCase::withoutTags($item['record']));
        $this->assertSame(['id' => $minor->public_id, 'name' => $minor->display_name], ApiTestCase::withoutTags($item['person']), 'An item that is given names its person.');
        $this->assertNull($item['takenBy']);
        $this->assertSame([], $item['notes']);
        $this->assertArrayNotHasKey($minor->public_id, $withGuardian);
        $this->assertSame($before, $this->ownRows(), 'Nothing of the queues was written for the item to come or go.');
    }

    public function test_an_item_about_a_person_is_given_only_to_a_caller_who_may_see_all_it_tells_of_them(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $namesOnly = $this->signedIn([Permission::MembersPersonListView]);
        $noMembers = $this->signedIn();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role'], $namesOnly['role'], $noMembers['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian(15);
        $item = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;

        $seen = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']);
        $count = fn (array $as): mixed => array_column((array) $this->callOperation('GET', '/api/v1/queues', headers: $as)->json('items'), 'count', 'key')['guardianMissing'] ?? null;

        $this->assertSame($minor->public_id, $seen[$minor->public_id]['person']['id'] ?? null);
        $this->assertGreaterThanOrEqual(1, $count($worker['headers']));
        $this->assertSame([], $this->itemsOf(QueueKey::GuardianMissing, $namesOnly['headers']), 'Who lists people and does not view them, and so does not see ages, is given no item that tells an age.');
        $this->assertSame(0, $count($namesOnly['headers']), 'Nor counts one.');
        $this->assertSame([], $this->itemsOf(QueueKey::GuardianMissing, $noMembers['headers']));
        $this->assertSame(0, $count($noMembers['headers']));
        foreach ([$namesOnly, $noMembers] as $caller) {
            $this->callOperationFromRead('POST', $item.'/take', headers: $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperationFromRead('POST', $item.'/release', headers: $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('POST', $item.'/notes', ['text' => 'Called the family.'], $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('POST', $item.'/notes', [], $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperationFromRead('POST', $item.'/take?unasked=1', headers: $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
    }

    public function test_the_items_of_a_queue_the_caller_holds_no_role_of_are_refused(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $outsider = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $this->giveQueue(QueueKey::Unreachable, [$outsider['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;

        $notTheirs = $this->callOperation('GET', '/api/v1/queues/guardianMissing/items', headers: $outsider['headers']);
        $undeclared = $this->callOperation('GET', '/api/v1/queues/notAQueue/items', headers: $outsider['headers']);

        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $undeclared->assertStatus(403);
        $this->assertSame(array_diff_key((array) $undeclared->json('error'), ['requestId' => true]), array_diff_key((array) $notTheirs->json('error'), ['requestId' => true]), 'A queue not theirs is refused exactly as a queue that does not exist.');
        $this->callOperationFromRead('POST', $item.'/take', headers: $outsider['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', $item.'/release', headers: $outsider['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $item.'/notes', ['text' => 'Called the family.'], $outsider['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', '/api/v1/queues/unreachable/items/'.$minor->public_id.'/take', headers: $outsider['headers'])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('POST', '/api/v1/queues/guardianMissing/items/'.$this->ids->next()->value.'/take', headers: $worker['headers'])->assertStatus(404);
        $this->callOperationFromRead('POST', '/api/v1/queues/guardianMissing/items/notAnId/take', headers: $worker['headers'])->assertStatus(404);
    }

    public function test_an_item_taken_by_one_person_is_refused_to_another_until_it_is_given_back(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;

        $taken = $this->callOperationFromRead('POST', $item.'/take', headers: $first['headers']);
        $this->travel(1)->minutes();
        $again = $this->callOperationFromRead('POST', $item.'/take', headers: $first['headers']);
        $refused = $this->callOperationFromRead('POST', $item.'/take', headers: $second['headers']);
        $notTheirsToGive = $this->callOperationFromRead('POST', $item.'/release', headers: $second['headers']);

        $taken->assertStatus(200);
        $this->assertAnswersAsDeclared($taken);
        $this->assertSame('no-store', $taken->headers->get('Cache-Control'));
        $this->assertSame($first['person']->public_id, $taken->json('takenBy.id'));
        $this->assertNotNull($taken->json('takenAt'));
        $again->assertStatus(200);
        $this->assertGreaterThan((string) $taken->json('takenAt'), (string) $again->json('takenAt'), 'Taking one\'s own item again renews the take.');
        $refused->assertStatus(409)->assertJsonPath('error.code', 'takenByAnother');
        $notTheirsToGive->assertStatus(409)->assertJsonPath('error.code', 'takenByAnother');
        $seenByOther = $this->itemsOf(QueueKey::GuardianMissing, $second['headers'], '&taken=true')[$minor->public_id];
        $this->assertSame($again->json('takenAt'), $seenByOther['takenAt'], 'Another worker sees that it is taken.');
        $this->assertSame($first['person']->public_id, $seenByOther['takenBy']['id'] ?? null, 'And by whom.');
        $this->assertArrayNotHasKey($minor->public_id, $this->itemsOf(QueueKey::GuardianMissing, $second['headers'], '&taken=false'));

        $released = $this->callOperationFromRead('POST', $item.'/release', headers: $first['headers']);

        $released->assertStatus(200)->assertJsonPath('takenBy', null);
        $this->assertIsString($released->json('etag'), 'A give back answers the item with its new tag.');
        $this->assertSame('no-store', $released->headers->get('Cache-Control'));
        $this->callOperationFromRead('POST', $item.'/release', headers: $first['headers'])->assertStatus(200);
        $this->assertSame($second['person']->public_id, $this->callOperationFromRead('POST', $item.'/take', headers: $second['headers'])->assertStatus(200)->json('takenBy.id'));
    }

    public function test_a_taken_item_that_leaves_the_queue_can_no_longer_be_taken_or_given_back(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;
        $this->callOperationFromRead('POST', $item.'/take', headers: $first['headers'])->assertStatus(200);

        $this->addGuardian($minor);

        $this->callOperationFromRead('POST', $item.'/take', headers: $second['headers'])->assertStatus(404);
        $this->callOperationFromRead('POST', $item.'/release', headers: $first['headers'])->assertStatus(404);
        $this->callOperation('POST', '/api/v1/queues/guardianMissing/items/'.$minor->public_id.'/notes', ['text' => 'Done.'], $first['headers'])->assertStatus(404);
        $this->assertArrayNotHasKey($minor->public_id, $this->itemsOf(QueueKey::GuardianMissing, $first['headers'], '&taken=true'));
    }

    public function test_a_note_is_kept_on_the_item_with_its_writer(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $notes = '/api/v1/queues/guardianMissing/items/'.$minor->public_id.'/notes';

        $first = $this->callOperation('POST', $notes, ['text' => 'Left a message for the family.'], $worker['headers']);
        $second = $this->callOperation('POST', $notes, ['text' => 'They will come in with the form.'], $worker['headers']);

        $first->assertStatus(201);
        $this->assertAnswersAsDeclared($first);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame(['Left a message for the family.', 'They will come in with the form.'], array_column((array) $second->json('notes'), 'text'));
        $this->assertSame($worker['person']->public_id, $second->json('notes.1.by.id'));
        $this->assertSame(
            ['Left a message for the family.', 'They will come in with the form.'],
            array_column($this->itemsOf(QueueKey::GuardianMissing, $worker['headers'])[$minor->public_id]['notes'], 'text'),
        );
        $this->callOperation('POST', $notes, ['text' => ''], $worker['headers'])->assertStatus(400);
        $this->callOperation('POST', $notes, ['text' => 'Fine.', 'pinned' => true], $worker['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pinned']]]);
    }

    public function test_a_repeat_of_a_note_with_the_same_idempotency_key_keeps_one_note(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $notes = '/api/v1/queues/guardianMissing/items/'.$minor->public_id.'/notes';
        $headers = [...$worker['headers'], 'Idempotency-Key' => 'addQueueItemNote-'.$this->ids->next()->value];

        $first = $this->callOperation('POST', $notes, ['text' => 'Called once.'], $headers)->assertStatus(201);
        $again = $this->callOperation('POST', $notes, ['text' => 'Called once.'], $headers)->assertStatus(201);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame(['Called once.'], array_column($this->itemsOf(QueueKey::GuardianMissing, $worker['headers'])[$minor->public_id]['notes'], 'text'));
    }

    public function test_the_item_operations_refuse_what_their_declarations_refuse(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $noRole = $this->callers->admin();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;

        foreach ([['GET', '/api/v1/queues/guardianMissing/items'], ['POST', $item.'/take'], ['POST', $item.'/release'], ['POST', $item.'/notes']] as [$method, $path]) {
            $this->callOperation($method, $path)->assertStatus(401);
            $this->callOperation($method, $path, $method === 'POST' ? ['text' => 'A note.'] : null, $noRole['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?taken=maybe', headers: $worker['headers'])->assertStatus(400);
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?person='.$minor->public_id, headers: $worker['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['person']]]);
        $this->callOperationFromRead('POST', $item.'/take?for=someone', headers: $worker['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['for']]]);
        $this->callOperationFromRead('POST', $item.'/release?for=someone', headers: $worker['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['for']]]);
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?cursor=notOneOfOurs', headers: $worker['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_a_take_lapses_after_the_set_time_and_holds_within_it(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
        $minor = $this->minorWithoutGuardian();
        $path = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;
        $this->callOperationFromRead('POST', $path.'/take', headers: $first['headers'])->assertStatus(200);

        $this->travel(QueueSettingNames::DEFAULT_TAKE_SECONDS - 60)->seconds();
        $first = [...$first, ...$this->callers->admin($first['person'])];
        $second = [...$second, ...$this->callers->admin($second['person'])];
        $this->callOperationFromRead('POST', $path.'/take', headers: $second['headers'])->assertStatus(409)->assertJsonPath('error.code', 'takenByAnother');
        $this->travel(61)->seconds();
        $lapsed = $this->itemsOf(QueueKey::GuardianMissing, $second['headers'])[$minor->public_id];

        $this->assertNull($lapsed['takenBy'], 'Past the set time the take has lapsed.');
        $this->assertNull($lapsed['takenAt']);
        $this->assertSame($second['person']->public_id, $this->callOperationFromRead('POST', $path.'/take', headers: $second['headers'])->assertStatus(200)->json('takenBy.id'), 'And anyone may take the item.');
    }

    public function test_a_take_falls_away_when_its_taker_can_no_longer_work_the_queue(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $third = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $second['role'], $third['role']], $manager['headers']);
        $ended = $this->minorWithoutGuardian();
        $offQueue = $this->minorWithoutGuardian();
        $suspended = $this->minorWithoutGuardian();
        $item = static fn (Person $minor): string => '/api/v1/queues/guardianMissing/items/'.$minor->public_id;
        $this->callOperationFromRead('POST', $item($ended).'/take', headers: $first['headers'])->assertStatus(200);
        $this->callOperationFromRead('POST', $item($offQueue).'/take', headers: $second['headers'])->assertStatus(200);
        $this->callOperationFromRead('POST', $item($suspended).'/take', headers: $third['headers'])->assertStatus(200);

        $grant = (new RoleGrant)->newQuery()->where('person_id', $first['person']->id)->where('role_id', $first['role']->id)->firstOrFail();
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $third['role']], $manager['headers']);
        $this->assertInstanceOf(Suspension::class, $this->app->make(Suspensions::class)->suspend($third['person'], 'Sample suspension.', ActedBy::person($manager['person'])));
        $other = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $third['role'], $other['role']], $manager['headers']);
        $items = $this->itemsOf(QueueKey::GuardianMissing, $other['headers']);

        foreach ([$ended, $offQueue, $suspended] as $minor) {
            $this->assertNull($items[$minor->public_id]['takenBy'], 'A take counts only while its taker can work the queue.');
            $this->assertSame($other['person']->public_id, $this->callOperationFromRead('POST', $item($minor).'/take', headers: $other['headers'])->assertStatus(200)->json('takenBy.id'));
        }
    }

    #[Group('slow')]
    public function test_a_note_s_writer_and_who_took_the_item_are_named_to_every_caller_who_reads_the_queue(): void
    {
        $manager = $this->manager();
        $writer = $this->signedIn();
        $reader = $this->signedIn();
        $this->giveQueue(QueueKey::SystemFaults, [$writer['role'], $reader['role']], $manager['headers']);
        $message = 'A sample failure '.$this->ids->next()->value;
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Error, $message, null, null, []));
        $line = (string) DB::table('log_entries')->where('message', $message)->value('public_id');
        $this->callOperation('POST', '/api/v1/queues/systemFaults/items/'.$line.'/notes', ['text' => 'Looking into it.'], $writer['headers'])->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/queues/systemFaults/items/'.$line.'/take', headers: $writer['headers'])->assertStatus(200);

        $item = $this->itemsOf(QueueKey::SystemFaults, $reader['headers'])[$line];

        $this->assertSame('Looking into it.', $item['notes'][0]['text'] ?? null);
        $this->assertSame([$writer['person']->public_id, $writer['person']->display_name], [$item['notes'][0]['by']['id'] ?? null, $item['notes'][0]['by']['name'] ?? null], 'A caller who may not view people is still told who wrote the note, by id and name.');
        $this->assertSame($writer['person']->public_id, $item['takenBy']['id'] ?? null, 'And who took the item.');
        $this->assertNotNull($item['takenAt']);
    }

    public function test_a_merged_person_s_takes_and_notes_follow_them_to_the_person_kept(): void
    {
        $manager = $this->manager();
        $merged = $this->worker();
        $kept = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$merged['role'], $kept['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $path = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;
        $this->callOperationFromRead('POST', $path.'/take', headers: $merged['headers'])->assertStatus(200);
        $this->callOperationFromRead('POST', $path.'/notes', ['text' => 'Written before the merge.'], $merged['headers'])->assertStatus(201);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept['person'], $merged['person'], $kept['person']));
        $item = $this->itemsOf(QueueKey::GuardianMissing, $kept['headers'])[$minor->public_id];

        $this->assertSame($kept['person']->public_id, $item['takenBy']['id'] ?? null);
        $this->assertSame($kept['person']->public_id, $item['notes'][0]['by']['id'] ?? null);
        $this->assertSame(0, DB::table('queue_item_takes')->where('person_id', $merged['person']->id)->count());
        $this->assertSame(0, DB::table('queue_item_notes')->where('person_id', $merged['person']->id)->count());
        $this->callOperationFromRead('POST', $path.'/release', headers: $kept['headers'])->assertStatus(200);
    }

    public function test_the_notes_and_the_take_on_an_item_about_a_merged_person_follow_to_the_kept_persons_item(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $kept = $this->minorWithoutGuardian(14);
        $merged = $this->minorWithoutGuardian(14);
        $mergedItem = '/api/v1/queues/guardianMissing/items/'.$merged->public_id;
        $this->callOperationFromRead('POST', $mergedItem.'/take', headers: $worker['headers'])->assertStatus(200);
        $this->callOperation('POST', $mergedItem.'/notes', ['text' => 'Written on the merged record.'], $worker['headers'])->assertStatus(201);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $items = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']);

        $this->assertArrayNotHasKey($merged->public_id, $items);
        $this->assertSame('Written on the merged record.', $items[$kept->public_id]['notes'][0]['text'] ?? null);
        $this->assertSame($worker['person']->public_id, $items[$kept->public_id]['takenBy']['id'] ?? null);
        $this->assertSame(0, DB::table('queue_item_notes')->where('record_reference', $merged->public_id)->count());
        $this->assertSame(0, DB::table('queue_item_takes')->where('record_reference', $merged->public_id)->count());
    }
}
