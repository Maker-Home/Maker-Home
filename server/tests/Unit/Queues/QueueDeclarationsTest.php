<?php

declare(strict_types=1);

namespace Tests\Unit\Queues;

use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use Tests\Support\Queues\ListedFacts;
use Tests\TestCase;

/**
 * The queues the parts declare (docs/design.md QUE-1, QUE-3, D155): each part that owns a queue's fact
 * declares it once from its own service provider, the declarations are given in the catalogue's order,
 * and a queue's reader is made only when its items are asked for.
 */
final class QueueDeclarationsTest extends TestCase
{
    public function test_every_queue_of_the_catalogue_is_declared_by_its_part_with_a_name_and_the_role_it_starts_with(): void
    {
        $declared = $this->app->make(QueueDeclarations::class)->all();

        $this->assertSame(QueueKey::cases(), array_map(static fn (QueueDeclaration $declaration): QueueKey => $declaration->key, $declared));
        $this->assertSame(['Guardian missing', 'Unreachable', 'Gone quiet', 'System faults', 'Security events'], array_map(static fn (QueueDeclaration $declaration): string => $declaration->name, $declared));
        foreach ($declared as $declaration) {
            $this->assertSame([$declaration->key->startingRole()], $declaration->startingRoles);
        }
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
