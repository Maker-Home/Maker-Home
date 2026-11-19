<?php

/*
 * What a reader reads is a fact on its own record (docs/design.md ACC-24): `hardware.credential_types`, the
 * values of the types of credential a piece reads, a list of one or more, never null. Every piece on file
 * reads the codes a camera or a 2D scanner reads, every type but the access card, as every reader did
 * before, so no card is read at any reader until an admin says it reads cards. Run again, it changes
 * nothing.
 */

declare(strict_types=1);

use App\Enums\Access\AccessCredentialType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The table. */
    private const string TABLE = 'hardware';

    /** The column it gains. */
    private const string COLUMN = 'credential_types';

    /** The check that the column is a list of one type or more. */
    private const string CHECK = 'hardware_credential_types_a_list';

    /**
     * Add the column, fill it on every piece on file, then hold it never null and never empty.
     */
    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->jsonb(self::COLUMN)->nullable();
            });
        }
        $codes = json_encode(array_map(static fn (AccessCredentialType $type): string => $type->value, AccessCredentialType::codes()), JSON_THROW_ON_ERROR);
        DB::table(self::TABLE)->whereNull(self::COLUMN)->update([self::COLUMN => $codes]);
        DB::statement('ALTER TABLE '.self::TABLE.' ALTER COLUMN '.self::COLUMN.' SET NOT NULL');
        DB::statement('ALTER TABLE '.self::TABLE.' DROP CONSTRAINT IF EXISTS '.self::CHECK);
        DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT '.self::CHECK." CHECK (jsonb_typeof(credential_types) = 'array' AND jsonb_array_length(credential_types) > 0)");
    }
};
