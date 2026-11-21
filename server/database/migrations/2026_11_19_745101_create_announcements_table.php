<?php

/*
 * The announcements (docs/design.md MSG-12): a title and a body shown on the homes until it is retired.
 * `announcements` keeps the title, the body, whether it is shown on the website too, who posted it (a person,
 * or an integration key that called alone, at most one of the two), the one blast its other places were sent
 * by (null where it went to the homes alone), and when it was retired. When it was posted is its
 * `created_at`. Where it went beyond the website is that blast's, kept once there.
 *
 * Like every record table it has no default but its key and public id, and its references act on nothing
 * (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('title');
            $table->text('body');
            $table->boolean('on_website');
            $table->foreignId('posted_by_person_id')->nullable()->constrained('people');
            $table->foreignId('posted_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->foreignId('blast_id')->nullable()->unique()->constrained('blasts');
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('posted_by_person_id');
            $table->index('posted_by_integration_key_id');
        });
        DB::statement('ALTER TABLE announcements ADD CONSTRAINT announcements_one_posted_by CHECK (posted_by_person_id IS NULL OR posted_by_integration_key_id IS NULL)');
        DB::statement('CREATE INDEX announcements_current ON announcements (id) WHERE retired_at IS NULL');
    }
};
