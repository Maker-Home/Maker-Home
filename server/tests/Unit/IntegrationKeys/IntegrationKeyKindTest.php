<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use PHPUnit\Framework\TestCase;

/**
 * A key's kind, told from what it is given (docs/design.md API-17): a frontend's key holds stating the
 * caller's address and nothing else; any key without that permission is general; the two never mix.
 */
final class IntegrationKeyKindTest extends TestCase
{
    public function test_the_frontends_one_permission_alone_is_a_frontends_key(): void
    {
        $this->assertSame(IntegrationKeyKind::Frontend, IntegrationKeyKind::of([Permission::SystemCallerAddressState]));
    }

    public function test_a_key_without_it_is_general(): void
    {
        $this->assertSame(IntegrationKeyKind::General, IntegrationKeyKind::of([Permission::SystemJobView]));
        $this->assertSame(IntegrationKeyKind::General, IntegrationKeyKind::of([Permission::SystemJobView, Permission::MembersPersonList]));
    }

    public function test_the_frontends_permission_beside_another_fits_no_kind(): void
    {
        $this->assertNull(IntegrationKeyKind::of([Permission::SystemCallerAddressState, Permission::SystemJobView]));
        $this->assertNull(IntegrationKeyKind::of([Permission::SystemJobView, Permission::SystemCallerAddressState]));
    }
}
