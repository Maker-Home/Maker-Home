<?php

/*
 * For the tests only: a migration that changes nothing, so an upgrade that applies it can be read for
 * when it applied.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Change nothing.
     */
    public function up(): void {}
};
