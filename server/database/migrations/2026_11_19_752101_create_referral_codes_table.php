<?php

/*
 * The referral codes of members (docs/design.md REF-1): one for each person at most, made when the member
 * asks for it and never before. A code is random and tells nothing of its member (SEC-10). A record,
 * audited, with a public id; no column has a default and no foreign key acts by itself (R51).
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
        Schema::create('referral_codes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->text('code')->unique();
            $table->timestampsTz(6);
        });
    }
};
