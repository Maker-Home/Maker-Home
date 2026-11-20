<?php

/*
 * Whether a certification removes a person from the channel of the course that grants it once their holding
 * of it expires or is revoked (docs/design.md SLK-12, CERT-6). Every certification made before does not;
 * the column then keeps no default, since a certification's is set where it is made. Who is in the channel
 * is worked out at each run from who holds the certification then, and kept nowhere.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add whether a certification removes people from its course's channel.
     */
    public function up(): void
    {
        Schema::table('certifications', function (Blueprint $certifications): void {
            $certifications->boolean('removes_from_course_channel')->default(false);
        });
        DB::statement('ALTER TABLE certifications ALTER COLUMN removes_from_course_channel DROP DEFAULT');
    }
};
