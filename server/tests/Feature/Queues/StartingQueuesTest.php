<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Enums\Catalogue\QueueKey;
use App\Services\Queues\StartingQueueSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The starting queues (docs/design.md QUE-3, D155): the install makes a record for every declared queue,
 * given to the starting role its part names, as the system's doing; making them again makes nothing, and
 * a queue someone changed is left as they set it.
 */
final class StartingQueuesTest extends TestCase
{
    public function test_every_declared_queue_has_a_record_made_at_install_and_making_them_again_makes_nothing(): void
    {
        foreach (QueueKey::cases() as $queue) {
            $record = DB::table('queues')->where('queue_key', $queue->value)->value('public_id');
            $this->assertIsString($record, $queue->value);
            $this->assertTrue(DB::table('roles')->where('name', $queue->startingRole())->exists(), "The starting role of {$queue->value} is a starting role.");
            $this->assertSame(StartingQueueSeeder::CAUSE, DB::table('audit_entries')->where('record_table', 'queues')->where('record_public_id', $record)->orderBy('sequence')->value('cause'));
        }
        $rows = DB::table('queue_roles')->count();

        $this->assertSame(0, $this->app->make(StartingQueueSeeder::class)->seed());
        $this->assertSame($rows, DB::table('queue_roles')->count());
    }

    public function test_each_starting_queue_was_given_its_starting_role_at_install(): void
    {
        $given = [];
        foreach (DB::table('audit_entries')->where('record_table', 'queue_roles')->where('action', 'created')->where('cause', StartingQueueSeeder::CAUSE)->pluck('changes') as $changes) {
            $fields = array_column((array) json_decode((string) $changes, true, 512, JSON_THROW_ON_ERROR), 'after', 'field');
            $given[] = [$fields['queueId'] ?? null, $fields['roleId'] ?? null];
        }

        foreach (QueueKey::cases() as $queue) {
            $pair = [DB::table('queues')->where('queue_key', $queue->value)->value('public_id'), DB::table('roles')->where('name', $queue->startingRole())->value('public_id')];
            $this->assertContains($pair, $given, $queue->value);
        }
        $this->assertCount(count(QueueKey::cases()), $given, 'Each was given its one starting role and no other.');
    }
}
