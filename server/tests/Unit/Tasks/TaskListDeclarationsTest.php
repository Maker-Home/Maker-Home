<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Contracts\Tasks\TaskListReader;
use App\Contracts\Tasks\TaskListSummary;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\TaskRecordType;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Tests\Support\Tasks\ListedDetails;
use Tests\TestCase;

/**
 * The task lists the parts declare (docs/design.md QUE-1, QUE-3, D155): each part that owns a task list's fact
 * declares it once from its own service provider, the declarations are given in the catalogue's order,
 * and a task list's reader is made only when its items are asked for. The first phase's five task lists are each
 * declared by name; a later part asserts its own task list in its own test, and nothing here names one.
 */
final class TaskListDeclarationsTest extends TestCase
{
    public function test_the_declared_task_lists_are_of_the_catalogue_in_its_order_each_with_a_name_and_the_role_it_starts_with(): void
    {
        $declared = $this->app->make(TaskListDeclarations::class)->all();
        $keys = array_map(static fn (TaskListDeclaration $declaration): TaskListKey => $declaration->key, $declared);

        $this->assertNotSame([], $declared);
        $this->assertSame(array_values(array_filter(TaskListKey::cases(), static fn (TaskListKey $key): bool => in_array($key, $keys, true))), $keys);
        $names = array_map(static fn (TaskListDeclaration $declaration): string => $declaration->name, $declared);
        $this->assertSame($names, array_values(array_unique($names)), 'No two task lists share a name.');
        foreach ($declared as $declaration) {
            $this->assertSame([$declaration->key->startingRole()], $declaration->startingRoles, $declaration->key->value);
        }
    }

    public function test_each_task_list_of_the_first_phase_is_declared_with_its_name(): void
    {
        $declarations = $this->app->make(TaskListDeclarations::class);

        foreach ([
            'Guardian missing' => TaskListKey::GuardianMissing,
            'Unreachable' => TaskListKey::Unreachable,
            'Gone quiet' => TaskListKey::GoneQuiet,
            'System faults' => TaskListKey::SystemFaults,
            'Security events' => TaskListKey::SecurityEvents,
        ] as $name => $key) {
            $this->assertSame($name, $declarations->find($key)?->name, $key->value);
        }
    }

    public function test_a_task_list_declared_after_others_is_listed_in_its_place_in_the_catalogue(): void
    {
        $declarations = new TaskListDeclarations;
        $declarations->declare(self::declaration(TaskListKey::GuardianMissing));
        $declarations->declare(self::declaration(TaskListKey::PaymentsWithNoMember));
        $declarations->declare(self::declaration(TaskListKey::SystemFaults));

        $this->assertSame([TaskListKey::GuardianMissing, TaskListKey::SystemFaults, TaskListKey::PaymentsWithNoMember], array_map(static fn (TaskListDeclaration $declaration): TaskListKey => $declaration->key, $declarations->all()));

        $declarations->declare(self::declaration(TaskListKey::PaymentsToRecover));

        $this->assertSame([TaskListKey::GuardianMissing, TaskListKey::SystemFaults, TaskListKey::PaymentsToRecover, TaskListKey::PaymentsWithNoMember], array_map(static fn (TaskListDeclaration $declaration): TaskListKey => $declaration->key, $declarations->all()));
    }

    public function test_declarations_are_given_in_the_catalogue_s_order_whatever_order_they_came_in(): void
    {
        $declarations = new TaskListDeclarations;
        $declarations->declare(self::declaration(TaskListKey::SystemFaults));
        $declarations->declare(self::declaration(TaskListKey::GuardianMissing));

        $this->assertSame([TaskListKey::GuardianMissing, TaskListKey::SystemFaults], array_map(static fn (TaskListDeclaration $declaration): TaskListKey => $declaration->key, $declarations->all()));
        $this->assertSame(TaskListKey::SystemFaults, $declarations->find(TaskListKey::SystemFaults)?->key);
        $this->assertNull($declarations->find(TaskListKey::GoneQuiet), 'A task list no part declared is not there.');
    }

    public function test_a_task_list_declared_twice_is_refused(): void
    {
        $declarations = new TaskListDeclarations;
        $declarations->declare(self::declaration(TaskListKey::Unreachable));

        $this->expectException(\LogicException::class);
        $declarations->declare(self::declaration(TaskListKey::Unreachable));
    }

    public function test_a_task_list_has_a_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TaskListDeclaration(TaskListKey::GoneQuiet, '  ', [], static fn (): TaskListReader => new ListedDetails([]));
    }

    public function test_a_reader_is_made_only_when_asked_for(): void
    {
        $made = 0;
        $declaration = new TaskListDeclaration(TaskListKey::GoneQuiet, 'Sample list', [], static function () use (&$made): TaskListReader {
            $made++;

            return new ListedDetails([]);
        });

        $this->assertSame(0, $made);
        $this->assertSame([], $declaration->reader()->list());
        $this->assertSame(1, $made);
    }

    public function test_a_reader_added_to_a_task_list_before_or_after_it_is_declared_gives_its_items_beside_the_task_list_s_own(): void
    {
        $ownId = PublicId::fromText(str_repeat('a', PublicId::LENGTH));
        $addedId = PublicId::fromText(str_repeat('b', PublicId::LENGTH));
        $this->assertInstanceOf(PublicId::class, $ownId);
        $this->assertInstanceOf(PublicId::class, $addedId);
        $own = new TaskDetails(TaskRecordType::Payment, $ownId, null, new \DateTimeImmutable('@1800000000'));
        $added = new TaskDetails(TaskRecordType::HeldPayment, $addedId, null, new \DateTimeImmutable('@1800000000'));
        $before = new TaskListDeclarations;
        $before->addReader(TaskListKey::PaymentsWithNoMember, static fn (): TaskListReader => new ListedDetails([$added]));
        $before->declare(new TaskListDeclaration(TaskListKey::PaymentsWithNoMember, 'Sample list', [], static fn (): TaskListReader => new ListedDetails([$own])));
        $after = new TaskListDeclarations;
        $after->declare(new TaskListDeclaration(TaskListKey::PaymentsWithNoMember, 'Sample list', [], static fn (): TaskListReader => new ListedDetails([$own])));
        $after->addReader(TaskListKey::PaymentsWithNoMember, static fn (): TaskListReader => new ListedDetails([$added]));

        foreach ([$before, $after] as $declarations) {
            $reader = $declarations->find(TaskListKey::PaymentsWithNoMember)?->reader();
            $this->assertNotNull($reader);
            $this->assertSame([$own, $added], $reader->list());
            $this->assertSame(2, $reader->count());
            $this->assertSame($added, $reader->find($added->recordId));
            $this->assertSame($own, $reader->find($own->recordId));
            $this->assertSame('Sample list', $declarations->find(TaskListKey::PaymentsWithNoMember)?->name);
        }
        $this->assertNull((new TaskListDeclarations)->find(TaskListKey::PaymentsWithNoMember), 'A reader added alone declares no task list.');
    }

    public function test_a_task_list_names_its_own_summary_or_none_and_keeps_it_when_a_reader_is_added(): void
    {
        $summary = new class implements TaskListSummary
        {
            /**
             * Its notice.
             */
            #[\Override]
            public function notificationKey(): string
            {
                return 'sample.dailySummary';
            }

            /**
             * Nothing to say.
             *
             * @param  string  $day  The day.
             * @return ?array<string, string>
             */
            #[\Override]
            public function getValues(string $day): ?array
            {
                return null;
            }
        };
        $declarations = new TaskListDeclarations;
        $declarations->declare(new TaskListDeclaration(TaskListKey::PaymentsWithNoMember, 'Sample list', [], static fn (): TaskListReader => new ListedDetails([]), static fn (): TaskListSummary => $summary));
        $declarations->addReader(TaskListKey::PaymentsWithNoMember, static fn (): TaskListReader => new ListedDetails([]));

        $this->assertSame($summary, $declarations->find(TaskListKey::PaymentsWithNoMember)?->summary());
        $this->assertNull(self::declaration(TaskListKey::GoneQuiet)->summary(), 'A task list that names none posts the plain line.');
    }

    /**
     * A declaration with no items.
     *
     * @param  TaskListKey  $key  Its key.
     */
    private static function declaration(TaskListKey $key): TaskListDeclaration
    {
        return new TaskListDeclaration($key, 'Sample list', [], static fn (): TaskListReader => new ListedDetails([]));
    }
}
