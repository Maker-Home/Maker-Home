<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Roles;

use App\ApiClient\PermissionHolder;
use App\ApiClient\PersonReference;
use App\Support\Admin\Roles\ShellAccess;
use PHPUnit\Framework\TestCase;

/**
 * Who has a shell: every system admin with a tick where the setting names them, and those it names who
 * are not among them apart, split by whether the API answered that they hold the role no longer; a save
 * sends only the ticks that changed.
 */
final class ShellAccessTest extends TestCase
{
    public function test_each_admin_is_ticked_where_listed_and_the_rest_of_the_list_stands_apart(): void
    {
        $holders = [new PermissionHolder('"r79790586d3ee15905285e8265853033b"', new PersonReference('adminOneAdminOneAdmin1', '"r676911fb256e21f1eda0cc5ccb869b22"', 'One', null), [], [], []), new PermissionHolder('"r07ff0ae8976d1279b3f643d9747c4f4b"', new PersonReference('adminTwoAdminTwoAdmin2', '"r30590e5d7221eeced3e2bffccc585f44"', 'Two', null), [], [], [])];

        $listed = (object) ['adminTwoAdminTwoAdmin2' => true, 'goneGoneGoneGoneGone01' => true, 'hiddenHiddenHiddenHid1' => true];

        $shell = ShellAccess::of($holders, $listed, ['goneGoneGoneGoneGone01'], '"r0"');

        $this->assertSame([['id' => 'adminOneAdminOneAdmin1', 'name' => 'One', 'listed' => false], ['id' => 'adminTwoAdminTwoAdmin2', 'name' => 'Two', 'listed' => true]], $shell->admins);
        $this->assertSame(['goneGoneGoneGoneGone01', 'hiddenHiddenHiddenHid1'], ShellAccess::apart($holders, ShellAccess::listedIds($listed)));
        $this->assertSame(['goneGoneGoneGoneGone01'], $shell->noLonger);
        $this->assertSame(['hiddenHiddenHiddenHid1'], $shell->unseen, 'One the API did not answer for is never shown as no longer a system admin.');
        $this->assertSame(['adminTwoAdminTwoAdmin2', 'goneGoneGoneGoneGone01', 'hiddenHiddenHiddenHid1'], $shell->listed());
    }

    public function test_a_setting_with_nothing_set_or_not_an_object_ticks_nobody(): void
    {
        $holders = [new PermissionHolder('"r79790586d3ee15905285e8265853033b"', new PersonReference('adminOneAdminOneAdmin1', '"r676911fb256e21f1eda0cc5ccb869b22"', 'One', null), [], [], [])];

        $this->assertFalse(ShellAccess::of($holders, null, [], '"r0"')->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, 'adminOneAdminOneAdmin1', [], '"r0"')->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, ['adminOneAdminOneAdmin1'], [], '"r0"')->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, new \stdClass, [], '"r0"')->admins[0]['listed']);
        $this->assertSame([], ShellAccess::of($holders, (object) ['otherOtherOtherOther01' => false], [], '"r0"')->listed());
    }

    public function test_a_save_adds_each_newly_ticked_takes_off_each_unticked_and_names_nobody_else(): void
    {
        $patch = ShellAccess::patch(['keptKeptKeptKeptKept01', 'addedAddedAddedAdded01'], ['keptKeptKeptKeptKept01', 'offOffOffOffOffOffOff1']);

        $this->assertEquals((object) ['addedAddedAddedAdded01' => true, 'offOffOffOffOffOffOff1' => null], $patch);
        $this->assertEquals(new \stdClass, ShellAccess::patch(['keptKeptKeptKeptKept01'], ['keptKeptKeptKeptKept01']));
    }

    public function test_two_admins_saving_from_forms_drawn_from_one_list_each_send_only_their_own_change(): void
    {
        $drawn = ['keptKeptKeptKeptKept01', 'offOffOffOffOffOffOff1'];

        $first = ShellAccess::patch(['keptKeptKeptKeptKept01'], $drawn);
        $second = ShellAccess::patch(['keptKeptKeptKeptKept01', 'offOffOffOffOffOffOff1', 'addedAddedAddedAdded01'], $drawn);

        $this->assertEquals((object) ['offOffOffOffOffOffOff1' => null], $first);
        $this->assertEquals((object) ['addedAddedAddedAdded01' => true], $second, 'The second names neither the one the first took off nor anyone it did not change.');
    }
}
