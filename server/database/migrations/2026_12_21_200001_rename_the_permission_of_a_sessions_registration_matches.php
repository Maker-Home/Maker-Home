<?php

/*
 * The permission of the lookup of a session's registrations by a typed name follows its path,
 * /sessions/{sessionId}/registrationMatches (HW-11, EVT-9): `events.registrationSearch.view` becomes
 * `events.registrationMatch.view` wherever it is held, in a role, in what a certification carries and in an
 * integration key's list, so whoever held the one holds the other. Its twin for a session's own instructor
 * is built in and held nowhere.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The key as it was, and as it is now. */
    private const array PERMISSIONS = ['events.registrationSearch.view' => 'events.registrationMatch.view'];

    /**
     * Rename the key wherever it is held.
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
