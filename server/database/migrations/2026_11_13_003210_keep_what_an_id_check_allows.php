<?php

/*
 * An ID check seen before a sign-in address is changed for a person allows one change, of one address,
 * for a short time (docs/design.md MEM-21, D119). The check keeps the address the volunteer asked for,
 * whether the volunteer held the global admin permission, which decides at confirmation whether a
 * person who holds a role by then may be changed, and when the check was used, which every outcome of a
 * confirmation marks, so a confirmation that changed nothing does not leave it good. A check made before
 * this names no address and was never marked used, so it allows no change: the ID is seen again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the address asked for, whether a system admin asked, and when the check was used.
     */
    public function up(): void
    {
        Schema::table('sign_in_address_checks', function (Blueprint $table): void {
            $table->text('new_address')->nullable();
            $table->boolean('by_system_admin')->nullable();
            $table->timestampTz('used_at')->nullable();
        });
    }
};
