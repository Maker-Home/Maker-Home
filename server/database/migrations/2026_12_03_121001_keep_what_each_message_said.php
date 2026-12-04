<?php

/*
 * Every message keeps what it said, and an admin's message keeps whom it was sent as (docs/design.md MSG-8,
 * ADM-2). `messages.subject` and `messages.body` hold the subject and the text as they were handed to the
 * transport, each secret parameter written as its name, null for a message no transport was handed and for
 * every message recorded before now. Two indexes serve the filters of the list of messages, each ending in
 * the list's order: the notification, which a source is, and the moment it was made, which a span of days is.
 * `admin_messages.sent_as` says whether the message went as the admin or as the organization's general
 * sender, and `sender_shown` the words the person saw as the sender. The messages admins wrote before now
 * are deleted with their deliveries, through the records' audit path as the system's doing, since they hold
 * neither fact; nothing is converted.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Enums\CredentialType;
use App\Models\Notifications\AdminMessage;
use App\Models\Notifications\Message;
use App\Services\Audit\AuditedConnection;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:keepWhatEachMessageSaid';

    /**
     * Add the columns and the indexes, and delete the admins' messages written before now.
     */
    public function up(): void
    {
        Schema::table('messages', static function (Blueprint $table): void {
            $table->text('subject')->nullable();
            $table->text('body')->nullable();
            $table->index(['notification_key', 'id']);
            $table->index(['created_at', 'id']);
        });

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            foreach ((new AdminMessage)->newQuery()->orderBy('id')->get() as $written) {
                foreach ((new Message)->newQuery()->where('origin', $written->public_id)->orderBy('id')->get() as $delivery) {
                    $delivery->delete();
                }
                $this->deleteKept($written);
            }
        });

        Schema::table('admin_messages', static function (Blueprint $table): void {
            $table->text('sent_as');
            $table->text('sender_shown');
        });
        DB::statement("ALTER TABLE admin_messages ADD CONSTRAINT admin_messages_sent_as CHECK (sent_as IN ('admin', 'organization'))");
    }

    /**
     * Delete one admin's message through the audit path: one statement and one entry. A message kept as
     * written is never removed by its model, which refuses it, so the row is removed through the path itself.
     *
     * @param  AdminMessage  $message  The message, as loaded.
     *
     * @throws LogicException When the message is not on the guarded connection, or the statement removed no row.
     */
    private function deleteKept(AdminMessage $message): void
    {
        $connection = $message->getConnection();
        if (! $connection instanceof AuditedConnection) {
            throw new LogicException('A record is written only on the guarded connection.');
        }
        $key = $message->getKey();
        $connection->recordServices()->auditPath->write($message, AuditAction::Deleted, static function () use ($key): bool {
            if (DB::delete('DELETE FROM admin_messages WHERE id = ?', [$key]) !== 1) {
                throw new LogicException('The message to delete was not found.');
            }

            return true;
        });
    }
};
