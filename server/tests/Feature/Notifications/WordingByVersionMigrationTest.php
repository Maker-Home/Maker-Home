<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Services\Audit\MigrationWindow;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The migration that keeps a notification's wording by version (docs/design.md NTF-1, D201, R277): the
 * table is put back as it was, with a wording for each channel, inside a transaction that is rolled back,
 * and the migration is run on it. Email's wording becomes the long version and a chat message's the short
 * one, and of a notification edited for a direct message and for a shared place the one edited last is
 * kept.
 */
final class WordingByVersionMigrationTest extends TestCase
{
    public function test_email_wording_becomes_the_long_version_and_the_chat_wording_edited_last_the_short_one(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $tag = strtolower($ids->next()->value);
        $keys = ['both' => "test.{$tag}Both", 'direct' => "test.{$tag}Direct", 'later' => "test.{$tag}Later"];
        $now = CarbonImmutable::now();
        $rows = [
            [$keys['both'], 'email', 'Subject of the email', 'Body of the email', 5],
            [$keys['both'], 'chatDirectMessage', null, 'The direct message, edited first', 4],
            [$keys['both'], 'chatChannel', null, 'The post, edited last', 1],
            [$keys['direct'], 'chatDirectMessage', null, 'The only chat wording', 3],
            [$keys['later'], 'chatChannel', null, 'The post, edited first', 3],
            [$keys['later'], 'chatDirectMessage', null, 'The direct message, edited last', 2],
        ];
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function () use ($rows, $ids, $now): void {
                DB::statement('ALTER TABLE notification_wordings ADD COLUMN channel text');
                DB::statement("UPDATE notification_wordings SET channel = CASE WHEN version = 'long' THEN 'email' ELSE 'chatDirectMessage' END");
                DB::statement('ALTER TABLE notification_wordings DROP COLUMN version');
                foreach ($rows as [$key, $channel, $subject, $body, $minutesAgo]) {
                    $at = $now->subMinutes($minutesAgo);
                    DB::table('notification_wordings')->insert(['public_id' => $ids->next()->value, 'notification_key' => $key, 'channel' => $channel, 'subject' => $subject, 'body' => $body, 'created_at' => $at, 'updated_at' => $at]);
                }
                (require database_path('migrations/2026_11_14_299001_keep_notification_wording_by_version.php'))->up();
            });

            $kept = DB::table('notification_wordings')->whereIn('notification_key', array_values($keys))->orderBy('notification_key')->orderBy('version')
                ->get(['notification_key', 'version', 'subject', 'body'])->map(static fn (object $row): array => (array) $row)->all();
            $this->assertSame([
                ['notification_key' => $keys['both'], 'version' => 'long', 'subject' => 'Subject of the email', 'body' => 'Body of the email'],
                ['notification_key' => $keys['both'], 'version' => 'short', 'subject' => null, 'body' => 'The post, edited last'],
                ['notification_key' => $keys['direct'], 'version' => 'short', 'subject' => null, 'body' => 'The only chat wording'],
                ['notification_key' => $keys['later'], 'version' => 'short', 'subject' => null, 'body' => 'The direct message, edited last'],
            ], $kept);
            $this->assertFalse(Schema::hasColumn('notification_wordings', 'channel'), 'The channel column is gone.');
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(Schema::hasColumn('notification_wordings', 'version'));
    }
}
