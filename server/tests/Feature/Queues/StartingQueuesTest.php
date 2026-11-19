<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\ActorContext;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\QueueKey;
use App\Models\Permissions\Role;
use App\Models\Queues\Queue;
use App\Models\Queues\QueueRole;
use App\Models\Queues\QueueSharedPlace;
use App\Services\Permissions\RoleService;
use App\Services\Queues\QueueSettings;
use App\Services\Queues\StartingQueueSeeder;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\Queues\ListedFacts;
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
        foreach ($this->declaredKeys() as $queue) {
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

        foreach ($this->declaredKeys() as $queue) {
            $pair = [DB::table('queues')->where('queue_key', $queue->value)->value('public_id'), DB::table('roles')->where('starting_key', StartingRoles::keyOf($queue->startingRole()))->value('public_id')];
            $this->assertContains($pair, $given, $queue->value);
        }
        $this->assertCount(count($this->declaredKeys()), $given, 'Each was given its one starting role and no other.');
    }

    public function test_the_security_events_queue_starts_posting_each_item_to_the_alert_place_and_every_other_queue_posts_nothing(): void
    {
        foreach ($this->declaredKeys() as $queue) {
            $record = DB::table('queues')->where('queue_key', $queue->value)->value('public_id');
            $changes = DB::table('audit_entries')->where('record_table', 'queues')->where('record_public_id', $record)->where('action', 'created')->value('changes');
            $fields = array_column((array) json_decode((string) $changes, true, 512, JSON_THROW_ON_ERROR), 'after', 'field');

            $this->assertSame($queue === QueueKey::SecurityEvents ? 'alertPlace' : 'none', $fields['postingMode'] ?? null, $queue->value);
        }
    }

    public function test_every_starting_role_was_made_with_its_key(): void
    {
        foreach (StartingRoles::all() as $definition) {
            $this->assertSame(StartingRoles::keyOf($definition->name), DB::table('roles')->where('name', $definition->name)->orderBy('id')->value('starting_key'), $definition->name);
        }
        $this->assertSame(count(StartingRoles::all()), DB::table('roles')->whereNotNull('starting_key')->count(), 'No other role has a key.');
    }

    public function test_a_queue_declared_later_is_given_its_starting_role_by_its_key_whatever_it_is_called_now(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(QueueSettings::class);
        $actors = $this->app->make(ActorContext::class);
        DB::beginTransaction();
        try {
            $actors->actAs(FakeActorContext::person());
            $membership = (new Role)->newQuery()->where('starting_key', 'membership')->firstOrFail();
            $membership->name = 'Renamed membership';
            $membership->save();
            $namesake = $this->app->make(RoleService::class)->create(new RoleDefinition('Membership', AreaLevels::everywhere(Level::None), []));
            $admin = (new Role)->newQuery()->where('starting_key', 'systemAdmin')->firstOrFail();
            $admin->starting_key = null;
            $admin->save();
            foreach ([QueueKey::GuardianMissing, QueueKey::GoneQuiet] as $queue) {
                $record = (new Queue)->newQuery()->where('queue_key', $queue->value)->firstOrFail();
                foreach ((new QueueRole)->newQuery()->where('queue_id', $record->id)->get() as $row) {
                    $row->delete();
                }
                foreach ((new QueueSharedPlace)->newQuery()->where('queue_id', $record->id)->get() as $row) {
                    $row->delete();
                }
                $record->delete();
            }
            $actors->forget();

            $made = $this->app->make(StartingQueueSeeder::class)->seed();

            $this->assertSame(2, $made);
            $given = fn (QueueKey $queue): array => DB::table('queue_roles')->join('queues', 'queues.id', '=', 'queue_roles.queue_id')
                ->where('queues.queue_key', $queue->value)->pluck('queue_roles.role_id')->all();
            $this->assertSame([$membership->id], $given(QueueKey::GuardianMissing), 'The renamed starting role, not the role that took its name.');
            $this->assertNotContains($namesake->id, $given(QueueKey::GuardianMissing));
            $this->assertSame([], $given(QueueKey::GoneQuiet), 'A starting role that cannot be found gives the queue to no role.');
            $warned = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && ($entry['context']['queueKey'] ?? null) === QueueKey::GoneQuiet->value));
            $this->assertCount(1, $warned, 'And says so in the log.');
        } finally {
            DB::rollBack();
            $actors->forget();
        }
    }

    public function test_a_queue_of_the_catalogue_a_part_declares_later_is_made_with_its_starting_role_by_that_roles_key(): void
    {
        $declarations = $this->app->make(QueueDeclarations::class);
        $undeclared = array_values(array_filter(QueueKey::cases(), static fn (QueueKey $key): bool => $declarations->find($key) === null));
        if ($undeclared === []) {
            $this->assertCount(count(QueueKey::cases()), $declarations->all(), 'Every queue of the catalogue is declared, so none is left to declare later.');

            return;
        }
        $this->app->forgetInstance(QueueSettings::class);
        DB::beginTransaction();
        try {
            foreach ($undeclared as $queue) {
                $this->assertFalse(DB::table('queues')->where('queue_key', $queue->value)->exists(), $queue->value);
                $declarations->declare(new QueueDeclaration($queue, 'Sample '.$queue->value, [$queue->startingRole()], static fn (): QueueReader => new ListedFacts([])));
            }

            $this->assertSame(count($undeclared), $this->app->make(StartingQueueSeeder::class)->seed());

            foreach ($undeclared as $queue) {
                $key = StartingRoles::keyOf($queue->startingRole());
                $this->assertNotNull($key, $queue->value);
                $given = DB::table('queue_roles')->join('queues', 'queues.id', '=', 'queue_roles.queue_id')->join('roles', 'roles.id', '=', 'queue_roles.role_id')
                    ->where('queues.queue_key', $queue->value)->pluck('roles.starting_key')->all();
                $this->assertSame([$key], $given, $queue->value);
            }
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The queues the parts declare, in the catalogue's order.
     *
     * @return list<QueueKey>
     */
    private function declaredKeys(): array
    {
        return array_map(static fn (QueueDeclaration $declaration): QueueKey => $declaration->key, $this->app->make(QueueDeclarations::class)->all());
    }
}
