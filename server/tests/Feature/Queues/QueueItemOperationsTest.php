<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\QueueKey;

/**
 * The operations listQueueItems, takeQueueItem, releaseQueueItem and addQueueItemNote (docs/design.md
 * QUE-2, P6): an item is in a queue because of a fact and leaves when the fact changes, with nothing
 * written by the queues part; a person takes an item so that nobody else works it, and the take falls
 * away when the item leaves; notes stay with the record the item is about. An item, like its queue, is
 * reached only through a role the queue is given to.
 */
final class QueueItemOperationsTest extends QueuesTestCase
{
    public function test_an_item_appears_because_of_its_fact_and_leaves_when_the_fact_changes_with_nothing_written_by_the_queues(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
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
        $this->assertSame(['kind' => 'person', 'id' => $minor->public_id], $item['record']);
        $this->assertNull($item['person'], 'A worker who may not see the person\'s name is not given it.');
        $this->assertNull($item['takenBy']);
        $this->assertSame([], $item['notes']);
        $this->assertArrayNotHasKey($minor->public_id, $withGuardian);
        $this->assertSame($before, $this->ownRows(), 'Nothing of the queues was written for the item to come or go.');
    }

    public function test_a_caller_who_may_see_the_person_s_name_is_given_it(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn([Area::Members->value => Level::View]);
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian(15);

        $item = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers'])[$minor->public_id];

        $this->assertSame($minor->public_id, $item['person']['id'] ?? null);
    }

    public function test_the_items_of_a_queue_the_caller_holds_no_role_of_are_answered_as_not_found(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $outsider = $this->signedIn();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $this->giveQueue(QueueKey::Unreachable, [$outsider['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;

        $notTheirs = $this->callOperation('GET', '/api/v1/queues/guardianMissing/items', headers: $outsider['headers']);
        $undeclared = $this->callOperation('GET', '/api/v1/queues/notAQueue/items', headers: $outsider['headers']);

        $notTheirs->assertStatus(404);
        $this->assertSame($undeclared->getContent(), $notTheirs->getContent());
        $this->callOperation('PUT', $item.'/taker', headers: $outsider['headers'])->assertStatus(404);
        $this->callOperation('DELETE', $item.'/taker', headers: $outsider['headers'])->assertStatus(404);
        $this->callOperation('POST', $item.'/notes', ['text' => 'Called the family.'], $outsider['headers'])->assertStatus(404);
        $this->callOperation('PUT', '/api/v1/queues/unreachable/items/'.$minor->public_id.'/taker', headers: $outsider['headers'])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PUT', '/api/v1/queues/guardianMissing/items/'.$this->ids->next()->value.'/taker', headers: $worker['headers'])->assertStatus(404);
        $this->callOperation('PUT', '/api/v1/queues/guardianMissing/items/notAnId/taker', headers: $worker['headers'])->assertStatus(404);
    }

    public function test_an_item_taken_by_one_person_is_refused_to_another_until_it_is_given_back(): void
    {
        $manager = $this->manager();
        $first = $this->signedIn();
        $second = $this->signedIn();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $taker = '/api/v1/queues/guardianMissing/items/'.$minor->public_id.'/taker';

        $taken = $this->callOperation('PUT', $taker, headers: $first['headers']);
        $again = $this->callOperation('PUT', $taker, headers: $first['headers']);
        $refused = $this->callOperation('PUT', $taker, headers: $second['headers']);
        $notTheirsToGive = $this->callOperation('DELETE', $taker, headers: $second['headers']);

        $taken->assertStatus(200);
        $this->assertAnswersAsDeclared($taken);
        $this->assertSame('no-store', $taken->headers->get('Cache-Control'));
        $this->assertSame($first['person']->public_id, $taken->json('takenBy.id'));
        $this->assertNotNull($taken->json('takenAt'));
        $again->assertStatus(200);
        $this->assertSame($taken->json('takenAt'), $again->json('takenAt'), 'Taking one\'s own item again changes nothing.');
        $refused->assertStatus(409)->assertJsonPath('error.code', 'takenByAnother');
        $notTheirsToGive->assertStatus(409)->assertJsonPath('error.code', 'takenByAnother');
        $seenByOther = $this->itemsOf(QueueKey::GuardianMissing, $second['headers'], '&taken=true')[$minor->public_id];
        $this->assertSame($taken->json('takenAt'), $seenByOther['takenAt'], 'Another worker sees that it is taken.');
        $this->assertNull($seenByOther['takenBy'], 'And is not given the name of a person they may not see.');
        $this->assertArrayNotHasKey($minor->public_id, $this->itemsOf(QueueKey::GuardianMissing, $second['headers'], '&taken=false'));

        $released = $this->callOperation('DELETE', $taker, headers: $first['headers']);

        $released->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $released->headers->get('Cache-Control'));
        $this->callOperation('DELETE', $taker, headers: $first['headers'])->assertStatus(204);
        $this->assertSame($second['person']->public_id, $this->callOperation('PUT', $taker, headers: $second['headers'])->assertStatus(200)->json('takenBy.id'));
    }

    public function test_a_taken_item_that_leaves_the_queue_can_no_longer_be_taken_or_given_back(): void
    {
        $manager = $this->manager();
        $first = $this->signedIn();
        $second = $this->signedIn();
        $this->giveQueue(QueueKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $taker = '/api/v1/queues/guardianMissing/items/'.$minor->public_id.'/taker';
        $this->callOperation('PUT', $taker, headers: $first['headers'])->assertStatus(200);

        $this->addGuardian($minor);

        $this->callOperation('PUT', $taker, headers: $second['headers'])->assertStatus(404);
        $this->callOperation('DELETE', $taker, headers: $first['headers'])->assertStatus(404);
        $this->callOperation('POST', '/api/v1/queues/guardianMissing/items/'.$minor->public_id.'/notes', ['text' => 'Done.'], $first['headers'])->assertStatus(404);
        $this->assertArrayNotHasKey($minor->public_id, $this->itemsOf(QueueKey::GuardianMissing, $first['headers'], '&taken=true'));
    }

    public function test_a_note_is_kept_on_the_item_with_its_writer(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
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

    public function test_the_item_operations_refuse_what_their_declarations_refuse(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $noRole = $this->callers->admin();
        $personal = $this->callers->withPersonalToken($worker['person']);
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/queues/guardianMissing/items/'.$minor->public_id;

        foreach ([['GET', '/api/v1/queues/guardianMissing/items'], ['PUT', $item.'/taker'], ['DELETE', $item.'/taker'], ['POST', $item.'/notes']] as [$method, $path]) {
            $this->callOperation($method, $path)->assertStatus(401);
            $this->callOperation($method, $path, $method === 'POST' ? ['text' => 'A note.'] : null, $noRole['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation($method, $path, $method === 'POST' ? ['text' => 'A note.'] : null, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        }
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?taken=maybe', headers: $worker['headers'])->assertStatus(400);
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?person='.$minor->public_id, headers: $worker['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['person']]]);
        $this->callOperation('PUT', $item.'/taker?for=someone', headers: $worker['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['for']]]);
        $this->callOperation('DELETE', $item.'/taker?for=someone', headers: $worker['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['for']]]);
        $this->callOperation('GET', '/api/v1/queues/guardianMissing/items?cursor=notOneOfOurs', headers: $worker['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }
}
