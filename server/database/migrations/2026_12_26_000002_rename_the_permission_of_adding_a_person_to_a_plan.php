<?php

/*
 * Adding a person to a plan is a custom method, POST /memberships/{membershipId}/addPerson (MEM-2), so its
 * permission is its path's verb: `members.membershipPerson.create` becomes `members.membership.addPerson`,
 * and the payer's built-in `members.membershipPerson.mine.create` becomes `members.membership.mine.addPerson`,
 * wherever it is held, in a role, in what a certification carries and in an integration key's list, so
 * whoever held the one holds the other.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Each key held, and the key that takes its place. */
    private const array PERMISSIONS = [
        'members.membershipPerson.create' => 'members.membership.addPerson',
        'members.membershipPerson.mine.create' => 'members.membership.mine.addPerson',
    ];

    /**
     * Rename the keys wherever they are held.
     */
    public function up(): void
    {
        foreach (self::PERMISSIONS as $old => $new) {
            foreach (['role_permissions', 'certification_permissions'] as $table) {
                DB::update("UPDATE {$table} SET permission = ? WHERE permission = ?", [$new, $old]);
            }
            // An integration key holds its permissions as a list of keys.
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }
    }
};
