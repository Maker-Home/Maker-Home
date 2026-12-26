<?php

/*
 * Retiring an area and withdrawing a session request are custom methods, POST /areas/{areaId}/retire and
 * POST /sessionRequests/{sessionRequestId}/withdraw (ACC-29, EVT-17), so their permissions follow their verbs:
 * `access.area.delete` becomes `access.area.retire` and `events.sessionRequest.delete` becomes
 * `events.sessionRequest.withdraw` wherever each is held, in a role, in what a certification carries and in an
 * integration key's list, so whoever held the one holds the other. The twin for a person's own request is
 * built in and held nowhere.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Each key as it was, and as it is now. */
    private const array PERMISSIONS = [
        'access.area.delete' => 'access.area.retire',
        'events.sessionRequest.delete' => 'events.sessionRequest.withdraw',
    ];

    /**
     * Rename each key wherever it is held.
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
