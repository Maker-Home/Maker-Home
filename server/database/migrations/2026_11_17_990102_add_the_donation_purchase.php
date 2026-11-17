<?php

/*
 * The type of purchase `donation` (docs/design.md PAY-18, R617): a donation given at the donate page buys
 * from nothing, so its subject is null, the three columns of the subject together. Every other type names
 * its subject. Completing it may make a donation.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the type, let its subject be null, and let what completing it made be a donation.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE purchases DROP CONSTRAINT purchases_type');
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_type CHECK (type IN ('eventRegistration', 'membership', 'donation'))");
        DB::statement('ALTER TABLE purchases ALTER COLUMN subject_type DROP NOT NULL');
        DB::statement('ALTER TABLE purchases ALTER COLUMN subject_reference DROP NOT NULL');
        DB::statement('ALTER TABLE purchases ALTER COLUMN subject_name DROP NOT NULL');
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_subject_named CHECK ((subject_type IS NULL) = (type = 'donation') AND (subject_type IS NULL) = (subject_reference IS NULL) AND (subject_type IS NULL) = (subject_name IS NULL))");
        DB::statement('ALTER TABLE purchase_made DROP CONSTRAINT purchase_made_type');
        DB::statement("ALTER TABLE purchase_made ADD CONSTRAINT purchase_made_type CHECK (type IN ('invoice', 'eventRegistration', 'membership', 'donation'))");
    }
};
