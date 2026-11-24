<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use PHPUnit\Framework\TestCase;

/**
 * A key's type, told from what it is given (docs/design.md API-17, API-13): a frontend's key holds
 * stating the caller's address, alone or with the mark of a first-party frontend; any key without either
 * is general; the frontend's permission never mixes with another, and the mark is held only beside it.
 */
final class IntegrationKeyTypeTest extends TestCase
{
    public function test_the_frontends_one_permission_alone_is_a_frontends_key(): void
    {
        $this->assertSame(IntegrationKeyType::Frontend, IntegrationKeyType::of([Permission::SystemCallerAddressState]));
    }

    public function test_a_key_without_it_is_general(): void
    {
        $this->assertSame(IntegrationKeyType::General, IntegrationKeyType::of([Permission::SystemJobView, Permission::SystemScheduledJobView]));
        $this->assertSame(IntegrationKeyType::General, IntegrationKeyType::of([Permission::SystemJobView, Permission::SystemScheduledJobView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
    }

    public function test_the_frontends_permission_beside_another_fits_no_type(): void
    {
        $this->assertNull(IntegrationKeyType::of([Permission::SystemCallerAddressState, Permission::SystemJobView, Permission::SystemScheduledJobView]));
        $this->assertNull(IntegrationKeyType::of([Permission::SystemJobView, Permission::SystemScheduledJobView, Permission::SystemCallerAddressState]));
    }

    public function test_the_frontends_permission_with_the_mark_is_a_marked_frontends_key_in_either_order(): void
    {
        $this->assertSame(IntegrationKeyType::Frontend, IntegrationKeyType::of([Permission::SystemCallerAddressState, Permission::SystemSignInPass]));
        $this->assertSame(IntegrationKeyType::Frontend, IntegrationKeyType::of([Permission::SystemSignInPass, Permission::SystemCallerAddressState]));
        $this->assertTrue(IntegrationKeyType::marked([Permission::SystemSignInPass, Permission::SystemCallerAddressState]));
        $this->assertFalse(IntegrationKeyType::marked([Permission::SystemCallerAddressState]));
    }

    public function test_the_mark_fits_no_type_alone_or_beside_any_other_permission(): void
    {
        $this->assertNull(IntegrationKeyType::of([Permission::SystemSignInPass]));
        $this->assertNull(IntegrationKeyType::of([Permission::SystemSignInPass, Permission::SystemJobView, Permission::SystemScheduledJobView]));
        $this->assertNull(IntegrationKeyType::of([Permission::SystemCallerAddressState, Permission::SystemSignInPass, Permission::SystemJobView, Permission::SystemScheduledJobView]));
    }
}
