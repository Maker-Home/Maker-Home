<?php

/*
 * Setting a person's chat account by hand is a setter, PUT /people/{personId}/chatAccounts/{pluginId} (SLK-2),
 * so its permission follows its method: `messages.chatAccount.create` becomes `messages.chatAccount.edit`
 * wherever it is held, in a role, in what a certification carries and in an integration key's list, so
 * whoever held the one holds the other.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The key as it was, and as it is now. */
    private const array PERMISSIONS = ['messages.chatAccount.create' => 'messages.chatAccount.edit'];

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
