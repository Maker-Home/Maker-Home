<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Roles;

use App\ApiClient\PermissionHolder;
use App\ApiClient\PersonSummary;
use App\Support\Admin\Roles\ShellAccess;
use PHPUnit\Framework\TestCase;

/**
 * Who has a shell: every system admin with a tick where the setting names them, and those it names who
 * are not one now apart; a save sends only the ticks that changed.
 */
final class ShellAccessTest extends TestCase
{
    public function test_each_admin_is_ticked_where_listed_and_the_rest_of_the_list_stands_apart(): void
    {
        $holders = [new PermissionHolder(new PersonSummary('adminOneAdminOneAdmin1', 'One'), []), new PermissionHolder(new PersonSummary('adminTwoAdminTwoAdmin2', 'Two'), [])];

        $shell = ShellAccess::of($holders, (object) ['adminTwoAdminTwoAdmin2' => true, 'goneGoneGoneGoneGone01' => true]);

        $this->assertSame([['id' => 'adminOneAdminOneAdmin1', 'name' => 'One', 'listed' => false], ['id' => 'adminTwoAdminTwoAdmin2', 'name' => 'Two', 'listed' => true]], $shell->admins);
        $this->assertSame(['goneGoneGoneGoneGone01'], $shell->apart);
        $this->assertSame(['adminTwoAdminTwoAdmin2', 'goneGoneGoneGoneGone01'], $shell->listed());
    }

    public function test_a_setting_with_nothing_set_or_not_an_object_ticks_nobody(): void
    {
        $holders = [new PermissionHolder(new PersonSummary('adminOneAdminOneAdmin1', 'One'), [])];

        $this->assertFalse(ShellAccess::of($holders, null)->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, 'adminOneAdminOneAdmin1')->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, ['adminOneAdminOneAdmin1'])->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, new \stdClass)->admins[0]['listed']);
        $this->assertSame([], ShellAccess::of($holders, (object) ['otherOtherOtherOther01' => false])->apart);
    }

    public function test_a_save_adds_each_newly_ticked_takes_off_each_unticked_and_names_nobody_else(): void
    {
        $patch = ShellAccess::patch(['keptKeptKeptKeptKept01', 'addedAddedAddedAdded01'], ['keptKeptKeptKeptKept01', 'offOffOffOffOffOffOff1']);

        $this->assertEquals((object) ['addedAddedAddedAdded01' => true, 'offOffOffOffOffOffOff1' => null], $patch);
        $this->assertEquals(new \stdClass, ShellAccess::patch(['keptKeptKeptKeptKept01'], ['keptKeptKeptKeptKept01']));
    }
}
