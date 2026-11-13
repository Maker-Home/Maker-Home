<?php

/*
 * When each given role was last used (docs/design.md PRM-8, D154): one row a holding, the moment the
 * permission function last answered yes because of that role. It is a working table, a stamp written
 * outside the audit path, so a call that uses a role writes no audit entry; it is stamped at most once an
 * hour for a holding, so a busy admin's calls do not each write. A holding never used has no row. What a
 * person may do is still worked out when asked; only the moment of use, which nothing else records, is
 * kept.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('role_grant_uses', function (Blueprint $table): void {
            $table->foreignId('role_grant_id')->primary()->constrained('role_grants');
            $table->timestampTz('last_used_at', 6);
        });
    }
};
