<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\AdminMessageSentAs;
use App\Enums\Notifications\Channel;
use App\Jobs\Notifications\SendAdminMessageNotice;
use App\Models\Notifications\AdminMessage;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Notifications\AdminMessageSettings;
use App\Support\Notifications\MessageWriter;
use App\Support\Notifications\Recipient;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The messages admins write to one person from the person's page (ADM-2, MSG-8, P6, P12): the
 * one writer and reader of {@see AdminMessage}. A message is written where the person can be reached by email
 * or by chat direct message, as the one decider of channels answers it for what the system sends by itself
 * ({@see ChannelChoice::reaches()}), and refused otherwise. The notice is sent by a job pushed in the
 * transaction that wrote the message, so a message rolled back tells nobody; it goes on the channels the
 * person chose ({@see AdminMessageNotices}). No count of its own holds: the operation's rate limit class
 * does (SEC-7). The message is sent as the admin, by display name, "An admin" for an integration key, or as the
 * organization's general sender, whose words are a setting ({@see AdminMessageSettings}); the words the person
 * is shown are kept on the row as they were then. Whether the person was reached is read from the messages of
 * the row's origin, never kept. The row answers who wrote each of the messages its notice sent, for the one
 * list of messages ({@see MessageOriginReader}).
 */
final readonly class AdminMessages implements MessageOriginReader
{
    /** Who a message an integration key wrote is from, sent as the admin. */
    public const string AN_ADMIN = 'An admin';

    /** The channels a message from an admin goes on. */
    private const array CHANNELS = [Channel::Email, Channel::ChatDirectMessage];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a message is written in. Its default
     *                                                    connection is asked at each call.
     * @param  ChannelChoice  $channels  Whether the person can be reached.
     * @param  Dispatcher  $jobs  Pushes the notice of a message.
     * @param  KeyColumns  $keyColumns  Writes who wrote a message.
     * @param  SettingsReader  $settings  The organization's general sender.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ChannelChoice $channels,
        private Dispatcher $jobs,
        private KeyColumns $keyColumns,
        private SettingsReader $settings,
        private LoggerInterface $log,
    ) {}

    /**
     * Write a message to a person, inside a transaction of its own, and push its notice.
     *
     * @param  Person  $to  The person written to.
     * @param  ActedBy  $by  Who writes it: a person, or an integration key.
     * @param  string  $text  What they wrote, 1 to 4,000 characters, already checked.
     * @param  AdminMessageSentAs  $sentAs  Whom it is sent as: the admin, or the organization's general sender.
     * @return AdminMessage|Refusal The message. A refusal with code `channelUnsupported` for a person with no
     *                              email address and no chat account that works.
     */
    public function write(Person $to, ActedBy $by, string $text, AdminMessageSentAs $sentAs): AdminMessage|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($to, $by, $text, $sentAs): AdminMessage|Refusal {
            if (! $this->reachable($to)) {
                return new Refusal(RefusalCode::ChannelUnsupported, "You can't message this person. They have no email or chat account that works.", 'The person has no address on email or chat direct message that is not on the do-not-send list.');
            }
            $message = new AdminMessage([
                'person_id' => $to->id,
                ...$this->keyColumns->columns($by, 'admin_messages', 'written'),
                'text' => $text,
                'sent_as' => $sentAs,
                'sender_shown' => $sentAs === AdminMessageSentAs::Organization
                    ? $this->settings->text(AdminMessageSettings::SENDER_NAME)
                    : ($by->person->display_name ?? self::AN_ADMIN),
            ]);
            $message->save();
            $this->jobs->dispatch(new SendAdminMessageNotice($message->public_id));
            $this->log->info('An admin wrote to a person', ['adminMessageId' => $message->public_id, 'personId' => $to->public_id]);

            return $message;
        });
    }

    /**
     * A message by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?AdminMessage
    {
        return AdminMessage::query()->where('public_id', $publicId)->first();
    }

    /**
     * The person a message was written to.
     *
     * @param  AdminMessage  $message  The message.
     */
    public function personOf(AdminMessage $message): Person
    {
        return Person::query()->whereKey($message->person_id)->firstOrFail();
    }

    /**
     * Who wrote the messages some origins sent, each an admin's message by its public id, read in one
     * statement: the writer, a person or a key, as the row keeps them, and the sender's words where the message
     * went as the organization's general sender, which name nobody.
     *
     * @param  list<string>  $origins  The origins, each a message's public id.
     * @return array<string, MessageWriter> By origin; one that is no admin's message is left out.
     */
    #[\Override]
    public function getWriters(array $origins): array
    {
        if ($origins === []) {
            return [];
        }
        $writers = [];
        foreach (AdminMessage::query()->whereIn('public_id', array_values(array_unique($origins)))->get() as $message) {
            $writers[$message->public_id] = $message->sent_as === AdminMessageSentAs::Organization
                ? MessageWriter::sender($message->sender_shown)
                : new MessageWriter($message->written_by_person_id, $message->written_by_integration_key_id, null, null);
        }

        return $writers;
    }

    /**
     * Move the messages to and by the person a merge merges away to the person it keeps (MEM-14).
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveForMerge(PersonMerge $merge): void
    {
        foreach (AdminMessage::personColumns() as $column) {
            foreach (AdminMessage::query()->where($column, $merge->from->id)->orderBy('id')->get() as $message) {
                $message->movePersonReference($column, $merge);
            }
        }
    }

    /**
     * Whether the person can be reached on either channel a message from an admin goes on.
     *
     * @param  Person  $person  The person.
     */
    private function reachable(Person $person): bool
    {
        foreach (self::CHANNELS as $channel) {
            if ($this->channels->reaches($channel, Recipient::person($person))) {
                return true;
            }
        }

        return false;
    }
}
