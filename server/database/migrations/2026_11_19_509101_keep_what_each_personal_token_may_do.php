<?php

/*
 * A person chooses what a personal token may do as they make it, up to everything they may do themselves
 * (docs/design.md API-18, API-24). The choice is kept on the token's own record, `sign_in_sessions.scopes`: a
 * list of the scopes it carries, written once as the token is made and never changed, and read at each call
 * of the token, where it wins over the copy the token itself carries. Only a personal token's record keeps
 * one. A personal token made before this, or by older code still running while the update finishes, keeps
 * none, null, and carries everything, as every personal token did before. No row is changed. Run again, it
 * changes nothing.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The table. */
    private const string TABLE = 'sign_in_sessions';

    /** The column it gains. */
    private const string COLUMN = 'scopes';

    /** The check that only a personal token keeps a choice, and a choice is a list of one scope or more. */
    private const string CHECK = 'sign_in_sessions_scopes_of_a_personal_token';

    /**
     * Add the column and its check.
     */
    public function up(): void
    {
        if (Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }
        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->jsonb(self::COLUMN)->nullable();
        });
        DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT '.self::CHECK." CHECK (scopes IS NULL OR (type = 'personalToken' AND jsonb_typeof(scopes) = 'array' AND jsonb_array_length(scopes) > 0))");
    }
};
