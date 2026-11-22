<?php

declare(strict_types=1);

namespace Tests\Unit\Queues;

use App\Contracts\Queues\QueueReader;
use App\Contracts\Queues\QueueSummary;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\QueueRecordType;
use App\Support\PublicId;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use Tests\Support\Queues\ListedFacts;
use Tests\TestCase;

/**
 * The queues the parts declare (docs/design.md QUE-1, QUE-3, D155): each part that owns a queue's fact
 * declares it once from its own service provider, the declarations are given in the catalogue's order,
 * and a queue's reader is made only when its items are asked for. The first phase's five queues are each
 * declared by name; a later part asserts its own queue in its own test, and nothing here names one.
 */
final class QueueDeclarationsTest extends TestCase
{
    public function test_the_declared_queues_are_of_the_catalogue_in_its_order_each_with_a_name_and_the_role_it_starts_with(): void
    {
        $declared = $this->app->make(QueueDeclarations::class)->all();
        $keys = array_map(static fn (QueueDeclaration $declaration): QueueKey => $declaration->key, $declared);

        $this->assertNotSame([], $declared);
        $this->assertSame(array_values(array_filter(QueueKey::cases(), static fn (QueueKey $key): bool => in_array($key, $keys, true))), $keys);
        $names = array_map(static fn (QueueDeclaration $declaration): string => $declaration->name, $declared);
        $this->assertSame($names, array_values(array_unique($names)), 'No two queues share a name.');
        foreach ($declared as $declaration) {
            $this->assertSame([$declaration->key->startingRole()], $declaration->startingRoles, $declaration->key->value);
        }
    }

    public function test_each_queue_of_the_first_phase_is_declared_with_its_name(): void
    {
        $declarations = $this->app->make(QueueDeclarations::class);

        foreach ([
            'Guardian missing' => QueueKey::GuardianMissing,
            'Unreachable' => QueueKey::Unreachable,
            'Gone quiet' => QueueKey::GoneQuiet,
            'System faults' => QueueKey::SystemFaults,
            'Security events' => QueueKey::SecurityEvents,
        ] as $name => $key) {
            $this->assertSame($name, $declarations->find($key)?->name, $key->value);
        }
    }

    public function test_a_queue_declared_after_others_is_listed_in_its_place_in_the_catalogue(): void
    {
        $declarations = new QueueDeclarations;
        $declarations->declare(self::declaration(QueueKey::GuardianMissing));
        $declarations->declare(self::declaration(QueueKey::PaymentsWithNoMember));
        $declarations->declare(self::declaration(QueueKey::SystemFaults));

        $this->assertSame([QueueKey::GuardianMissing, QueueKey::SystemFaults, QueueKey::PaymentsWithNoMember], array_map(static fn (QueueDeclaration $declaration): QueueKey => $declaration->key, $declarations->all()));

        $declarations->declare(self::declaration(QueueKey::PaymentsToRecover));

        $this->assertSame([QueueKey::GuardianMissing, QueueKey::SystemFaults, QueueKey::PaymentsToRecover, QueueKey::PaymentsWithNoMember], array_map(static fn (QueueDeclaration $declaration): QueueKey => $declaration->key, $declarations->all()));
    }

    public function test_declarations_are_given_in_the_catalogue_s_order_whatever_order_they_came_in(): void
    {
        $declarations = new QueueDeclarations;
        $declarations->declare(self::declaration(QueueKey::SystemFaults));
        $declarations->declare(self::declaration(QueueKey::GuardianMissing));

        $this->assertSame([QueueKey::GuardianMissing, QueueKey::SystemFaults], array_map(static fn (QueueDeclaration $declaration): QueueKey => $declaration->key, $declarations->all()));
        $this->assertSame(QueueKey::SystemFaults, $declarations->find(QueueKey::SystemFaults)?->key);
        $this->assertNull($declarations->find(QueueKey::GoneQuiet), 'A queue no part declared is not there.');
    }

    public function test_a_queue_declared_twice_is_refused(): void
    {
        $declarations = new QueueDeclarations;
        $declarations->declare(self::declaration(QueueKey::Unreachable));

        $this->expectException(\LogicException::class);
        $declarations->declare(self::declaration(QueueKey::Unreachable));
    }

    public function test_a_queue_has_a_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new QueueDeclaration(QueueKey::GoneQuiet, '  ', [], static fn (): QueueReader => new ListedFacts([]));
    }

    public function test_a_reader_is_made_only_when_asked_for(): void
    {
        $made = 0;
        $declaration = new QueueDeclaration(QueueKey::GoneQuiet, 'Sample queue', [], static function () use (&$made): QueueReader {
            $made++;

            return new ListedFacts([]);
        });

        $this->assertSame(0, $made);
        $this->assertSame([], $declaration->reader()->items());
        $this->assertSame(1, $made);
    }

    public function test_a_reader_added_to_a_queue_before_or_after_it_is_declared_gives_its_items_beside_the_queue_s_own(): void
    {
        $ownId = PublicId::fromText(str_repeat('a', 22));
        $addedId = PublicId::fromText(str_repeat('b', 22));
        $this->assertInstanceOf(PublicId::class, $ownId);
        $this->assertInstanceOf(PublicId::class, $addedId);
        $own = new QueueFact(QueueRecordType::Payment, $ownId, null, new \DateTimeImmutable('@1800000000'));
        $added = new QueueFact(QueueRecordType::HeldPayment, $addedId, null, new \DateTimeImmutable('@1800000000'));
        $before = new QueueDeclarations;
        $before->addReader(QueueKey::PaymentsWithNoMember, static fn (): QueueReader => new ListedFacts([$added]));
        $before->declare(new QueueDeclaration(QueueKey::PaymentsWithNoMember, 'Sample queue', [], static fn (): QueueReader => new ListedFacts([$own])));
        $after = new QueueDeclarations;
        $after->declare(new QueueDeclaration(QueueKey::PaymentsWithNoMember, 'Sample queue', [], static fn (): QueueReader => new ListedFacts([$own])));
        $after->addReader(QueueKey::PaymentsWithNoMember, static fn (): QueueReader => new ListedFacts([$added]));

        foreach ([$before, $after] as $declarations) {
            $reader = $declarations->find(QueueKey::PaymentsWithNoMember)?->reader();
            $this->assertNotNull($reader);
            $this->assertSame([$own, $added], $reader->items());
            $this->assertSame(2, $reader->count());
            $this->assertSame($added, $reader->find($added->recordId));
            $this->assertSame($own, $reader->find($own->recordId));
            $this->assertSame('Sample queue', $declarations->find(QueueKey::PaymentsWithNoMember)?->name);
        }
        $this->assertNull((new QueueDeclarations)->find(QueueKey::PaymentsWithNoMember), 'A reader added alone declares no queue.');
    }

    public function test_a_queue_names_its_own_summary_or_none_and_keeps_it_when_a_reader_is_added(): void
    {
        $summary = new class implements QueueSummary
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
            public function values(string $day): ?array
            {
                return null;
            }
        };
        $declarations = new QueueDeclarations;
        $declarations->declare(new QueueDeclaration(QueueKey::PaymentsWithNoMember, 'Sample queue', [], static fn (): QueueReader => new ListedFacts([]), static fn (): QueueSummary => $summary));
        $declarations->addReader(QueueKey::PaymentsWithNoMember, static fn (): QueueReader => new ListedFacts([]));

        $this->assertSame($summary, $declarations->find(QueueKey::PaymentsWithNoMember)?->summary());
        $this->assertNull(self::declaration(QueueKey::GoneQuiet)->summary(), 'A queue that names none posts the plain line.');
    }

    /**
     * A declaration with no items.
     *
     * @param  QueueKey  $key  Its key.
     */
    private static function declaration(QueueKey $key): QueueDeclaration
    {
        return new QueueDeclaration($key, 'Sample queue', [], static fn (): QueueReader => new ListedFacts([]));
    }
}
