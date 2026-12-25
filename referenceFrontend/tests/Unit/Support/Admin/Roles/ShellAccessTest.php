<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Roles;

use App\ApiClient\PermissionHolder;
use App\ApiClient\PersonReference;
use App\Support\Admin\Roles\ShellAccess;
use PHPUnit\Framework\TestCase;

/**
 * Who has a shell: every system admin with a tick where the setting names them, those it names who are not among them
 * apart, split by whether the API answered that they hold the role still, and a save sending only the ticks that
 * changed (OPS-31).
 */
final class ShellAccessTest extends TestCase
{
    public function test_each_admin_is_ticked_where_listed_and_the_rest_of_the_list_stands_apart(): void
    {
        $holders = [new PermissionHolder('"r79790586d3ee15905285e8265853033b"', new PersonReference('adminOne', '"r676911fb256e21f1eda0cc5ccb869b22"', 'One', null), [], [], []), new PermissionHolder('"r07ff0ae8976d1279b3f643d9747c4f4b"', new PersonReference('adminTwo', '"r30590e5d7221eeced3e2bffccc585f44"', 'Two', null), [], [], [])];

        $listed = (object) ['adminTwo' => true, 'goneGone' => true, 'hiddenHi' => true];

        $shell = ShellAccess::of($holders, $listed, ['goneGone'], '"r0"');

        $this->assertSame([['id' => 'adminOne', 'name' => 'One', 'listed' => false], ['id' => 'adminTwo', 'name' => 'Two', 'listed' => true]], $shell->admins);
        $this->assertSame(['goneGone', 'hiddenHi'], ShellAccess::apart($holders, ShellAccess::listedIds($listed)));
        $this->assertSame(['goneGone'], $shell->noLonger);
        $this->assertSame(['hiddenHi'], $shell->unseen, 'One the API did not answer for is never shown as no longer a system admin.');
        $this->assertSame(['adminTwo', 'goneGone', 'hiddenHi'], $shell->listed());
    }

    public function test_a_setting_with_nothing_set_or_not_an_object_ticks_nobody(): void
    {
        $holders = [new PermissionHolder('"r79790586d3ee15905285e8265853033b"', new PersonReference('adminOne', '"r676911fb256e21f1eda0cc5ccb869b22"', 'One', null), [], [], [])];

        $this->assertFalse(ShellAccess::of($holders, null, [], '"r0"')->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, 'adminOne', [], '"r0"')->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, ['adminOne'], [], '"r0"')->admins[0]['listed']);
        $this->assertFalse(ShellAccess::of($holders, new \stdClass, [], '"r0"')->admins[0]['listed']);
        $this->assertSame([], ShellAccess::of($holders, (object) ['otherOth' => false], [], '"r0"')->listed());
    }

    public function test_a_save_adds_each_newly_ticked_takes_off_each_unticked_and_names_nobody_else(): void
    {
        $patch = ShellAccess::patch(['keptKept', 'addedAdd'], ['keptKept', 'offOffOf']);

        $this->assertEquals((object) ['addedAdd' => true, 'offOffOf' => null], $patch);
        $this->assertEquals(new \stdClass, ShellAccess::patch(['keptKept'], ['keptKept']));
    }

    public function test_two_admins_saving_from_forms_drawn_from_one_list_each_send_only_their_own_change(): void
    {
        $drawn = ['keptKept', 'offOffOf'];

        $first = ShellAccess::patch(['keptKept'], $drawn);
        $second = ShellAccess::patch(['keptKept', 'offOffOf', 'addedAdd'], $drawn);

        $this->assertEquals((object) ['offOffOf' => null], $first);
        $this->assertEquals((object) ['addedAdd' => true], $second, 'The second names neither the one the first took off nor anyone it did not change.');
    }
}
