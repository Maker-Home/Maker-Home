<?php

/*
 * A signature that stops counting (docs/design.md AGR-2, MEM-14, D214): a merge voids each signature
 * typed while registering by the record whose sign-in is not kept, for itself or as a guardian, since it
 * was typed before anyone proved the address was theirs. The signature itself stays as it was written;
 * the void is a record of its own, `agreement_signature_voids`, one for a signature at most, with the
 * reason, and kept as written too. No column has a default and no foreign key acts (R51).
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
        Schema::create('agreement_signature_voids', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('agreement_signature_id')->unique()->constrained('agreement_signatures');
            $table->text('reason');
            $table->timestampsTz(6);
        });
    }
};
