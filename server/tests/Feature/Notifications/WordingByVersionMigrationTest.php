<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\AuditAction;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\WordingVersion;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Notifications\NotificationWordings;
use App\Services\Notifications\WordingVersionColumn;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\Wording;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\ApiTestCase;
use Tests\TestCase;

/**
 * The migration that keeps a notification's wording by version (docs/design.md NTF-1, D201, R277): the
 * table is put back as it was, with a wording for each channel, inside a transaction that is rolled back,
 * and the migration is run on it. Email's wording becomes the long version and a chat message's the short
 * one, and of a notification edited for a direct message and for a shared place the one edited last is
 * kept. Each move and each removal goes through the audit path, as the migration's doing. While the
 * migration is pending, the wording answered is the default and a change waits for the upgrade.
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
        $bodies = [];

        DB::beginTransaction();
        try {
            $window->during(static function () use ($rows, $ids, $now, &$bodies): void {
                DB::statement('ALTER TABLE notification_wordings ADD COLUMN channel text');
                DB::statement("UPDATE notification_wordings SET channel = CASE WHEN version = 'long' THEN 'email' ELSE 'chatDirectMessage' END");
                DB::statement('ALTER TABLE notification_wordings DROP COLUMN version');
                foreach ($rows as [$key, $channel, $subject, $body, $minutesAgo]) {
                    $at = $now->subMinutes($minutesAgo);
                    $publicId = $ids->next()->value;
                    $bodies[$publicId] = $body;
                    DB::table('notification_wordings')->insert(['public_id' => $publicId, 'notification_key' => $key, 'channel' => $channel, 'subject' => $subject, 'body' => $body, 'created_at' => $at, 'updated_at' => $at]);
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
            ], ApiTestCase::withoutTags($kept));
            $this->assertFalse(Schema::hasColumn('notification_wordings', 'channel'), 'The channel column is gone.');

            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $entries = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if (isset($bodies[$entry->recordPublicId])) {
                    $changes = [];
                    foreach ($entry->changes as $change) {
                        $changes[$change->field] = [$change->hasBefore ? $change->before : '(none)', $change->hasAfter ? $change->after : '(none)'];
                    }
                    $entries[] = [$bodies[$entry->recordPublicId], $entry->action, $entry->actor->cause, $entry->action === AuditAction::Deleted ? $changes['body'] : $changes['version']];
                }
            }
            usort($entries, static fn (array $one, array $other): int => [$one[1]->value, $one[0]] <=> [$other[1]->value, $other[0]]);
            $cause = 'migration:notificationWordingByVersion';
            $this->assertSame([
                ['The direct message, edited first', AuditAction::Deleted, $cause, ['The direct message, edited first', '(none)']],
                ['The post, edited first', AuditAction::Deleted, $cause, ['The post, edited first', '(none)']],
                ['Body of the email', AuditAction::Updated, $cause, [null, 'long']],
                ['The direct message, edited last', AuditAction::Updated, $cause, [null, 'short']],
                ['The only chat wording', AuditAction::Updated, $cause, [null, 'short']],
                ['The post, edited last', AuditAction::Updated, $cause, [null, 'short']],
            ], $entries, 'Each move is an update through the audit path, under the migration, and each removal a delete that carries its body.');
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(Schema::hasColumn('notification_wordings', 'version'));
    }

    public function test_while_the_migration_is_pending_the_default_wording_is_answered_and_a_change_waits_for_it(): void
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find('security.passwordChanged');
        $this->assertNotNull($entry);
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('ALTER TABLE notification_wordings ADD COLUMN channel text');
                DB::statement('ALTER TABLE notification_wordings DROP COLUMN version');
            });
            $wordings = $this->app->make(NotificationWordings::class, ['column' => new WordingVersionColumn($this->app->make(ConnectionResolverInterface::class))]);

            $this->assertEquals($entry->defaultWording(WordingVersion::Long), $wordings->wordingOf($entry, WordingVersion::Long));
            $this->assertEquals([$entry->defaultWording(WordingVersion::Long), $entry->defaultWording(WordingVersion::Short)], $wordings->wordingsOf($entry));
            $changed = $wordings->change($entry, [Wording::short('Your password changed at {when}.')], null);
            $this->assertInstanceOf(Refusal::class, $changed);
            $this->assertSame(RefusalCode::Unavailable, $changed->code);
        } finally {
            DB::rollBack();
        }
    }
}
