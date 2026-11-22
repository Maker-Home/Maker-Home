<?php

/*
 * An announcement has a start and an end, and a choice of who sees it on the website (docs/design.md MSG-12):
 * `starts_at` and `ends_at`, the end after the start, and `website_visibility`, `everyone` for the visitors'
 * home and every home of a person signed in, or `signedIn` for those homes alone. They take the place of
 * `on_website`. Whether it is scheduled, current or ended is worked out from them and when it was retired,
 * and never kept. The list is read newest start first, so the index on what was not retired goes and one on
 * the start comes.
 *
 * The rows already there are given a period from now for thirty days, shown to those signed in, by defaults
 * the table then drops, since a record table keeps none (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the period and the website choice, and drop the website tick.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE announcements ADD COLUMN starts_at timestamp(6) with time zone NOT NULL DEFAULT now()');
        DB::statement("ALTER TABLE announcements ADD COLUMN ends_at timestamp(6) with time zone NOT NULL DEFAULT now() + interval '30 days'");
        DB::statement("ALTER TABLE announcements ADD COLUMN website_visibility text NOT NULL DEFAULT 'signedIn'");
        DB::statement('ALTER TABLE announcements ALTER COLUMN starts_at DROP DEFAULT');
        DB::statement('ALTER TABLE announcements ALTER COLUMN ends_at DROP DEFAULT');
        DB::statement('ALTER TABLE announcements ALTER COLUMN website_visibility DROP DEFAULT');
        DB::statement("ALTER TABLE announcements ADD CONSTRAINT announcements_website_visibility CHECK (website_visibility IN ('everyone', 'signedIn'))");
        DB::statement('ALTER TABLE announcements ADD CONSTRAINT announcements_ends_after_it_starts CHECK (ends_at > starts_at)');
        DB::statement('ALTER TABLE announcements DROP COLUMN on_website');
        DB::statement('DROP INDEX announcements_current');
        DB::statement('CREATE INDEX announcements_starts_at ON announcements (starts_at, id)');
    }
};
