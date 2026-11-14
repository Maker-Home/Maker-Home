<?php

/*
 * A holding of a role can carry a limit (docs/design.md PRM-5): one record of one kind, so that the
 * permissions of its role that may be limited to that kind are given on that record alone.
 *
 * role_grants.limit_kind: the kind of record, a value of HoldingLimitKind; null for a holding with no
 * limit. role_grants.limit_record: that record's public id, which the part owning the kind answers for;
 * null exactly when the kind is. The record is named by its public id and not by a row key, because the
 * kinds are records of other parts' tables, so no foreign key can name them, and an audit entry keeps a
 * public id as it is.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Give each holding of a role a limit, none on every holding there is.
     */
    public function up(): void
    {
        Schema::table('role_grants', function (Blueprint $table): void {
            $table->text('limit_kind')->nullable();
            $table->text('limit_record')->nullable();
        });
        DB::statement('ALTER TABLE role_grants ADD CONSTRAINT role_grants_limit_whole CHECK ((limit_kind IS NULL) = (limit_record IS NULL))');
    }
};
