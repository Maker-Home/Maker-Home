<?php

/*
 * A piece of hardware's settings (docs/design.md HW-17): `hardware.settings`, every name its type states,
 * by name, checked against the type's list when set. Null while none was ever set, when each is at the
 * value it starts from.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        Schema::table('hardware', function (Blueprint $table): void {
            $table->jsonb('settings')->nullable();
        });
    }
};
