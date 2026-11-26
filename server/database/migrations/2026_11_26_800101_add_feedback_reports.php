<?php

/*
 * Feedback reports (docs/design.md ADM-19): `feedback_reports`, a record.
 *
 * A report is what a signed-in person sent with the Feedback button: its type, the message they typed, the
 * page it was sent from and what the page said about itself, the browser's details, the errors and the
 * requests the page had. The person who sent it, when it arrived and the release the server ran are the
 * server's own. The id the page gave the report is kept once for each sender, by the database, so a page that
 * sends it again stores nothing twice. It is new until it is closed once as done or declined, when, by whom;
 * reopening clears the close. Its screenshot and recording are stored files of the report. No column has a
 * default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of reports.
     */
    public function up(): void
    {
        Schema::create('feedback_reports', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('report_uuid');
            $table->text('type');
            $table->text('message');
            $table->text('url');
            $table->text('title')->nullable();
            $table->text('referrer')->nullable();
            $table->text('widget_version');
            $table->timestampTz('opened_at', 3);
            $table->timestampTz('sent_at', 3);
            $table->text('page_release')->nullable();
            $table->jsonb('client')->nullable();
            $table->jsonb('errors');
            $table->jsonb('requests');
            $table->jsonb('pages');
            $table->jsonb('attachments');
            $table->text('release')->nullable();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->text('closed_as')->nullable();
            $table->foreignId('closed_by_person_id')->nullable()->constrained('people');
            $table->foreignId('closed_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampsTz(6);

            $table->unique(['person_id', 'report_uuid']);
            $table->index('created_at');
            $table->index('closed_at');
        });
        DB::statement("ALTER TABLE feedback_reports ADD CONSTRAINT feedback_reports_type_known CHECK (type IN ('bug', 'feature', 'message'))");
        DB::statement("ALTER TABLE feedback_reports ADD CONSTRAINT feedback_reports_closed_as_known CHECK ((closed_at IS NULL AND closed_as IS NULL) OR (closed_at IS NOT NULL AND closed_as IN ('done', 'declined')))");
    }
};
