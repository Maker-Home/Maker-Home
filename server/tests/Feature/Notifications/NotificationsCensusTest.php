<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\WorkingTable;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\Message;
use App\Models\Notifications\NotificationDestination;
use App\Models\Notifications\NotificationWording;
use App\Models\Notifications\SuppressedAddress;
use App\Models\Notifications\UnlinkedChatAccount;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The notifications part's records pass the audit census (docs/design.md AUD-9, R51): every column and
 * every reference declared, no column the database fills, no foreign key that acts; and none of its
 * tables is a working table.
 */
final class NotificationsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['messages', 'notification_wordings', 'notification_destinations', 'suppressed_addresses', 'chat_accounts', 'unlinked_chat_accounts'];

    public function test_every_notifications_model_declares_every_column_and_reference(): void
    {
        $models = [Message::class, NotificationWording::class, NotificationDestination::class, SuppressedAddress::class, ChatAccount::class, UnlinkedChatAccount::class];

        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings($models));
    }

    public function test_no_notifications_table_has_a_default_or_a_foreign_key_that_acts_and_none_is_working_state(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
            $this->assertNotContains($table, array_map(static fn (WorkingTable $working): string => $working->value, WorkingTable::cases()));
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }
}
