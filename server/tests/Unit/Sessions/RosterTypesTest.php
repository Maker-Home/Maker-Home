<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Support\Sessions\RosterType;
use App\Support\Sessions\RosterTypes;
use PHPUnit\Framework\TestCase;

/**
 * The registry of roster types (docs/design.md EVT-1): a key is declared once, the types keep the order
 * declared, and a key no part declares falls back to the standard roster.
 */
final class RosterTypesTest extends TestCase
{
    public function test_a_key_declared_twice_throws(): void
    {
        $types = new RosterTypes;
        $types->declare(new RosterType('first', 'First'));

        $this->expectException(\LogicException::class);
        $types->declare(new RosterType('first', 'Another'));
    }

    public function test_the_types_keep_the_order_declared(): void
    {
        $types = new RosterTypes;
        $types->declare(new RosterType('second', 'Second'));
        $types->declare(new RosterType('first', 'First'));

        $this->assertSame(['second', 'first'], array_map(static fn (RosterType $type): string => $type->key, $types->all()));
    }

    public function test_the_type_in_force_is_the_key_where_it_is_declared_and_the_standard_roster_otherwise(): void
    {
        $types = new RosterTypes;
        $types->declare(new RosterType('tour', 'Tour'));

        $this->assertSame('tour', $types->inForce('tour'));
        $this->assertSame(RosterTypes::STANDARD, $types->inForce('goneAway'));
        $this->assertSame(RosterTypes::STANDARD, $types->inForce(null));
    }
}
