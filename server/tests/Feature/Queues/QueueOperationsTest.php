<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Enums\Catalogue\QueueKey;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The operations listQueues, readQueue and changeQueue (docs/design.md QUE-1, QUE-3, QUE-4, D155): a
 * person's home lists the queues given to a role they hold, with a count on each; which roles work a
 * queue is data on the queue, so changing them changes who sees it; and a queue posts where it is set
 * to, to transports that post to a shared place.
 */
final class QueueOperationsTest extends QueuesTestCase
{
    public function test_a_person_sees_the_queues_given_to_a_role_they_hold_and_changing_the_roles_changes_who_sees_them(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->minorWithoutGuardian();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role']], $manager['headers']);
        $this->giveQueue(QueueKey::GoneQuiet, [$first['role'], $second['role']], $manager['headers']);

        $firstSees = $this->callOperation('GET', '/api/v1/queues', headers: $first['headers']);
        $secondSees = $this->callOperation('GET', '/api/v1/queues', headers: $second['headers']);

        $firstSees->assertStatus(200);
        $this->assertAnswersAsDeclared($firstSees);
        $this->assertSame('no-store', $firstSees->headers->get('Cache-Control'));
        $this->assertSame(['guardianMissing', 'goneQuiet'], array_column((array) $firstSees->json('items'), 'key'));
        $this->assertGreaterThanOrEqual(1, $firstSees->json('items.0.count'));
        $this->assertSame(['key', 'etag', 'count', 'oldestSince'], array_keys((array) $firstSees->json('items.0')), 'A worker\'s list carries neither the queue\'s roles nor where it posts.');
        $this->assertSame(['goneQuiet'], array_column((array) $secondSees->json('items'), 'key'));
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items', headers: $second['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->giveQueue(QueueKey::GuardianMissing, [$second['role']], $manager['headers']);

        $this->assertSame(['goneQuiet'], array_column((array) $this->callOperation('GET', '/api/v1/queues', headers: $first['headers'])->json('items'), 'key'));
        $this->assertSame(['guardianMissing', 'goneQuiet'], array_column((array) $this->callOperation('GET', '/api/v1/queues', headers: $second['headers'])->json('items'), 'key'));
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?limit=1', headers: $second['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?limit=1', headers: $first['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_list_pages_by_cursor_and_refuses_a_cursor_it_did_not_give(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $declared = $this->declaredKeys();
        $this->assertGreaterThan(3, count($declared));
        foreach ($declared as $queue) {
            $this->giveQueue($queue, [$worker['role']], $manager['headers']);
        }

        $first = $this->callOperation('GET', '/api/v1/queues?limit=3', headers: $worker['headers']);
        $rest = $this->callOperation('GET', '/api/v1/queues?limit=200&cursor='.urlencode((string) $first->json('nextCursor')), headers: $worker['headers']);

        $values = array_map(static fn (QueueKey $queue): string => $queue->value, $declared);
        $this->assertSame(array_slice($values, 0, 3), array_column((array) $first->json('items'), 'key'));
        $rest->assertStatus(200);
        $this->assertSame(array_slice($values, 3), array_column((array) $rest->json('items'), 'key'));
        $this->assertNull($rest->json('nextCursor'));
        $this->callOperation('GET', '/api/v1/queues?cursor=notOneOfOurs', headers: $worker['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_a_worker_given_every_queue_is_answered_no_leaving_queue(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        foreach ($this->declaredKeys() as $queue) {
            $this->giveQueue($queue, [$worker['role']], $manager['headers']);
        }

        $listed = $this->callOperation('GET', '/api/v1/queues?limit=200', headers: $worker['headers']);

        $listed->assertStatus(200);
        $this->assertNull($listed->json('nextCursor'));
        $this->assertNotContains('leaving', array_column((array) $listed->json('items'), 'key'));
    }

    public function test_the_next_page_goes_on_from_the_cursor_s_queue_when_the_caller_no_longer_reaches_it(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $declared = $this->declaredKeys();
        $this->assertGreaterThan(3, count($declared));
        foreach ($declared as $queue) {
            $this->giveQueue($queue, [$worker['role']], $manager['headers']);
        }
        $first = $this->callOperation('GET', '/api/v1/queues?limit=2', headers: $worker['headers']);
        $this->assertSame([$declared[0]->value, $declared[1]->value], array_column((array) $first->json('items'), 'key'));
        $this->assertIsString($first->json('nextCursor'));

        $this->giveQueue($declared[1], [], $manager['headers']);
        $rest = $this->callOperation('GET', '/api/v1/queues?limit=2&cursor='.urlencode((string) $first->json('nextCursor')), headers: $worker['headers']);

        $rest->assertStatus(200);
        $this->assertSame([$declared[2]->value, $declared[3]->value], array_column((array) $rest->json('items'), 'key'));
    }

    public function test_listing_queues_refuses_what_its_declarations_refuse(): void
    {
        $noRole = $this->callers->admin();
        $worker = $this->signedIn();

        $this->callOperation('GET', '/api/v1/queues')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/queues', headers: $noRole['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/queues?sort=name', headers: $worker['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    public function test_a_queue_is_read_and_changed_by_a_manager_and_every_change_is_audited(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $transport = $this->transport();
        $before = DB::table('audit_entries')->whereIn('record_table', ['queues', 'queue_roles', 'queue_shared_places'])->count();

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/queues/goneQuiet', [
            'roleIds' => [$worker['role']->public_id],
            'posting' => ['mode' => 'dailySummary', 'sharedPlaces' => [['pluginId' => $transport->id->value, 'place' => 'placeholderChannel']]],
        ], $manager['headers']);
        $read = $this->callOperation('GET', '/api/v1/queues/goneQuiet', headers: $manager['headers']);

        $changed->assertStatus(200);
        $this->assertAnswersAsDeclared($changed);
        $this->assertSame('no-store', $changed->headers->get('Cache-Control'));
        $read->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertSame($changed->json(), $read->json());
        $this->assertSame([$worker['role']->public_id], $read->json('roleIds'));
        $this->assertSame(['mode' => 'dailySummary', 'sharedPlaces' => [['pluginId' => $transport->id->value, 'place' => 'placeholderChannel']]], ApiTestCase::withoutTags($read->json('posting')));
        $this->assertGreaterThan($before, DB::table('audit_entries')->whereIn('record_table', ['queues', 'queue_roles', 'queue_shared_places'])->count());

        $afterRoles = $this->callOperationFromRead('PATCH', '/api/v1/queues/goneQuiet', ['posting' => ['mode' => 'none', 'sharedPlaces' => []]], $manager['headers']);
        $this->assertSame([$worker['role']->public_id], $afterRoles->json('roleIds'), 'What is not sent is left as it was.');
        $this->assertSame(['mode' => 'none', 'sharedPlaces' => []], ApiTestCase::withoutTags($afterRoles->json('posting')));
    }

    public function test_a_change_naming_a_role_or_a_transport_that_is_not_there_is_refused_and_changes_nothing(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::Unreachable, [$worker['role']], $manager['headers']);
        $emailOnly = $this->transport(['carriesEmail']);

        $this->callOperationFromRead('PATCH', '/api/v1/queues/unreachable', ['roleIds' => [$this->ids->next()->value]], $manager['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['roleIds.0']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/queues/unreachable', ['posting' => ['mode' => 'dailySummary', 'sharedPlaces' => [['pluginId' => $emailOnly->id->value, 'place' => 'placeholderChannel']]]], $manager['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/queues/unreachable', ['roleIds' => [$this->ids->next()->value.'x']], $manager['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['roleIds.0']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/queues/unreachable', ['posting' => ['mode' => 'dailySummary', 'sharedPlaces' => [['pluginId' => $emailOnly->id->value.'x', 'place' => 'placeholderChannel']]]], $manager['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['posting.sharedPlaces.0.pluginId']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/queues/unreachable', [], $manager['headers'])->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/queues/unreachable', ['roleIds' => [], 'colour' => 'red'], $manager['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);

        $read = $this->callOperation('GET', '/api/v1/queues/unreachable', headers: $manager['headers']);
        $this->assertSame([$worker['role']->public_id], $read->json('roleIds'));
        $this->assertSame('none', $read->json('posting.mode'));
    }

    public function test_reading_and_changing_a_queue_refuse_what_their_declarations_refuse(): void
    {
        $worker = $this->signedIn();
        $manager = $this->manager();
        $this->giveQueue(QueueKey::SystemFaults, [$worker['role']], $manager['headers']);

        $this->callOperation('GET', '/api/v1/queues/systemFaults')->assertStatus(401);
        $this->callOperation('GET', '/api/v1/queues/systemFaults', headers: $worker['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/queues/systemFaults', ['roleIds' => []], $worker['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/queues/notAQueue', headers: $manager['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/queues/systemFaults?expand=roles', headers: $manager['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['expand']]]);
    }

    /**
     * The queues the parts declare, in the catalogue's order: the ones a list can hold.
     *
     * @return list<QueueKey>
     */
    private function declaredKeys(): array
    {
        return array_map(static fn (QueueDeclaration $declaration): QueueKey => $declaration->key, $this->app->make(QueueDeclarations::class)->all());
    }
}
