<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Enums\Events\EventType;
use App\Models\EventListings\EventPublisherDefault;
use App\Models\Integrations\PluginRecord;
use App\Support\EventListings\EventListingDestination;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The default of each destination an event is posted to, by type of event (docs/design.md EVT-38, P6): the one
 * writer of `event_publisher_defaults` and the one reader of it. A destination with no row for a type posts it.
 * While the migration that adds the table is pending ({@see EventPublisherDefaultsTable}), every destination posts
 * every type and nothing is read.
 */
final readonly class EventPublisherDefaultRepository
{
    /**
     * @param  EventPublisherDefaultsTable  $table  Whether the table is there yet.
     * @param  ConnectionResolverInterface  $connections  The transaction a change is written in. Its default connection is asked at each call.
     */
    public function __construct(
        private EventPublisherDefaultsTable $table,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Whether a destination posts a type of event by default.
     *
     * @param  int  $pluginRecordId  The destination's plugin's row key.
     * @param  EventType  $type  The type of event.
     */
    public function posts(int $pluginRecordId, EventType $type): bool
    {
        return $this->of($pluginRecordId)[$type->value];
    }

    /**
     * Whether a destination posts each type of event by default; both for a plugin with no row yet.
     *
     * @param  EventListingDestination  $destination  The destination.
     * @return array<value-of<EventType>, bool> By the type's value.
     */
    public function ofPlace(EventListingDestination $destination): array
    {
        return $destination->plugin->recordId === null ? $this->of(0) : $this->of($destination->plugin->recordId);
    }

    /**
     * Whether a destination posts each type of event by default.
     *
     * @param  int  $pluginRecordId  The destination's plugin's row key.
     * @return array<value-of<EventType>, bool> By the type's value.
     */
    public function of(int $pluginRecordId): array
    {
        $defaults = [];
        foreach (EventType::cases() as $type) {
            $defaults[$type->value] = true;
        }
        if (! $this->table->isThere()) {
            return $defaults;
        }
        foreach (EventPublisherDefault::query()->where('plugin_id', $pluginRecordId)->get() as $row) {
            $defaults[$row->event_type->value] = $row->posted;
        }

        return $defaults;
    }

    /**
     * Set a destination's defaults whole, one row for each type of event. A row that already says the same is
     * left as it is, so a repeat writes nothing. Events already published keep their listings as they are.
     *
     * @param  EventListingDestination  $destination  The destination.
     * @param  array<value-of<EventType>, bool>  $posted  Whether it posts each type, by the type's value.
     *
     * @throws \LogicException When the destination's plugin has no row or a type is missing.
     */
    public function set(EventListingDestination $destination, array $posted): void
    {
        $recordId = $destination->plugin->recordId ?? throw new \LogicException('A destination is a plugin on record.');
        $this->connections->connection()->transaction(function () use ($recordId, $posted): void {
            // The plugin's row is held first, so two settings at once are written one after the other.
            PluginRecord::query()->whereKey($recordId)->lockForUpdate()->first();
            foreach (EventType::cases() as $type) {
                $wanted = $posted[$type->value] ?? throw new \LogicException("A default is given for {$type->value}.");
                $row = EventPublisherDefault::query()->where('plugin_id', $recordId)->where('event_type', $type->value)->lockForUpdate()->first();
                if ($row === null) {
                    (new EventPublisherDefault(['plugin_id' => $recordId, 'event_type' => $type, 'posted' => $wanted]))->save();
                } elseif ($row->posted !== $wanted) {
                    $row->posted = $wanted;
                    $row->save();
                }
            }
        });
    }
}
