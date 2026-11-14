<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Roles;

use App\ApiClient\PermissionHolder;
use App\ApiClient\PersonSummary;
use App\Support\Admin\Roles\ShellAccess;
use PHPUnit\Framework\TestCase;

/**
 * Who has a shell: every system admin with a tick where the setting lists them, and those it lists who
 * are not one now apart.
 */
final class ShellAccessTest extends TestCase
{
    public function test_each_admin_is_ticked_where_listed_and_the_rest_of_the_list_stands_apart(): void
    {
        $holders = [new PermissionHolder(new PersonSummary('adminOneAdminOneAdmin1', 'One'), []), new PermissionHolder(new PersonSummary('adminTwoAdminTwoAdmin2', 'Two'), [])];

        $shell = ShellAccess::of($holders, ['adminTwoAdminTwoAdmin2', 'goneGoneGoneGoneGone01']);

        $this->assertSame([['id' => 'adminOneAdminOneAdmin1', 'name' => 'One', 'listed' => false], ['id' => 'adminTwoAdminTwoAdmin2', 'name' => 'Two', 'listed' => true]], $shell->admins);
        $this->assertSame(['goneGoneGoneGoneGone01'], $shell->apart);
    }

    public function test_a_setting_with_nothing_set_or_not_a_list_ticks_nobody(): void
    {
        $holders = [new PermissionHolder(new PersonSummary('adminOneAdminOneAdmin1', 'One'), [])];

        $this->assertFalse(ShellAccess::of($holders, null)->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, 'adminOneAdminOneAdmin1')->admins[0]['listed']);
        $this->assertSame([], ShellAccess::of($holders, [12, null])->apart);
    }
}
