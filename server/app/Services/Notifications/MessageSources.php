<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\Notifications\MessageSource;
use App\Models\Notifications\Message;
use App\Support\Notifications\NotificationCatalogue;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where a message came from (docs/design.md MSG-8, P6, API-5): the one class that decides it. A message of a
 * broadcast is a broadcast's; any other is of the source its notification's entry in the catalogue declares,
 * the system's where the entry declares none or the catalogue no longer holds it. The source is never stored,
 * so the filter of a list by source is one SQL rule over the message's own columns, written here.
 */
final readonly class MessageSources
{
    /**
     * @param  NotificationCatalogue  $catalogue  Which source each notification declares.
     */
    public function __construct(private NotificationCatalogue $catalogue) {}

    /**
     * Where one message came from.
     *
     * @param  Message  $message  The message.
     */
    public function of(Message $message): MessageSource
    {
        if ($message->broadcast_id !== null) {
            return MessageSource::Broadcast;
        }

        $entry = $message->notification_key === null ? null : $this->catalogue->find($message->notification_key);

        return $entry === null ? MessageSource::System : $entry->source;
    }

    /**
     * Keep a query of messages to those of some sources: one condition the database answers.
     *
     * @param  Builder<Message>  $query  The query.
     * @param  list<MessageSource>  $sources  The sources kept; none for every message.
     */
    public function keepTo(Builder $query, array $sources): void
    {
        if ($sources === []) {
            return;
        }
        $declared = $this->declaredKeys();
        $query->where(static function (Builder $any) use ($sources, $declared): void {
            foreach ($sources as $source) {
                if ($source === MessageSource::Broadcast) {
                    $any->orWhereNotNull('broadcast_id');

                    continue;
                }
                if ($source === MessageSource::System) {
                    $others = array_merge([], ...array_values($declared));
                    $any->orWhere(static function (Builder $system) use ($others): void {
                        $system->whereNull('broadcast_id');
                        if ($others !== []) {
                            $system->where(static fn (Builder $key): Builder => $key->whereNull('notification_key')->orWhereNotIn('notification_key', $others));
                        }
                    });

                    continue;
                }
                $keys = $declared[$source->value] ?? [];
                $any->orWhere(static fn (Builder $written): Builder => $written->whereNull('broadcast_id')->whereIn('notification_key', $keys === [] ? [''] : $keys));
            }
        });
    }

    /**
     * The keys of the notifications that declare each source but the system's.
     *
     * @return array<string, list<string>> By the source's value.
     */
    private function declaredKeys(): array
    {
        $keys = [];
        foreach ($this->catalogue->all() as $entry) {
            if ($entry->source !== MessageSource::System) {
                $keys[$entry->source->value][] = $entry->key;
            }
        }

        return $keys;
    }
}
