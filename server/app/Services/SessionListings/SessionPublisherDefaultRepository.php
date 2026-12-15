<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Enums\Sessions\ProgramType;
use App\Models\Integrations\PluginRecord;
use App\Models\SessionListings\SessionPublisherDefault;
use App\Support\SessionListings\SessionListingDestination;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The default of each destination a session is posted to, by type of session (docs/design.md EVT-38, P6): the one
 * writer of `session_publisher_defaults` and the one reader of it. A destination with no row for a type posts it.
 * While the migration that adds the table is pending ({@see SessionPublisherDefaultsTable}), every destination posts
 * every type and nothing is read.
 */
final readonly class SessionPublisherDefaultRepository
{
    /**
     * @param  SessionPublisherDefaultsTable  $table  Whether the table is there yet.
     * @param  ConnectionResolverInterface  $connections  The transaction a change is written in. Its default connection is asked at each call.
     */
    public function __construct(
        private SessionPublisherDefaultsTable $table,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Whether a destination posts a type of session by default.
     *
     * @param  int  $pluginRecordId  The destination's plugin's row key.
     * @param  ProgramType  $type  The type of session.
     */
    public function posts(int $pluginRecordId, ProgramType $type): bool
    {
        return $this->of($pluginRecordId)[$type->value];
    }

    /**
     * Whether a destination posts each type of session by default; both for a plugin with no row yet.
     *
     * @param  SessionListingDestination  $destination  The destination.
     * @return array<value-of<ProgramType>, bool> By the type's value.
     */
    public function ofPlace(SessionListingDestination $destination): array
    {
        return $destination->plugin->recordId === null ? $this->of(0) : $this->of($destination->plugin->recordId);
    }

    /**
     * Whether a destination posts each type of session by default.
     *
     * @param  int  $pluginRecordId  The destination's plugin's row key.
     * @return array<value-of<ProgramType>, bool> By the type's value.
     */
    public function of(int $pluginRecordId): array
    {
        $defaults = [];
        foreach (ProgramType::cases() as $type) {
            $defaults[$type->value] = true;
        }
        if (! $this->table->isThere()) {
            return $defaults;
        }
        foreach (SessionPublisherDefault::query()->where('plugin_id', $pluginRecordId)->get() as $row) {
            $defaults[$row->program_type->value] = $row->posted;
        }

        return $defaults;
    }

    /**
     * Set a destination's defaults whole, one row for each type of session. A row that already says the same is
     * left as it is, so a repeat writes nothing. Sessions already published keep their listings as they are.
     *
     * @param  SessionListingDestination  $destination  The destination.
     * @param  array<value-of<ProgramType>, bool>  $posted  Whether it posts each type, by the type's value.
     *
     * @throws \LogicException When the destination's plugin has no row or a type is missing.
     */
    public function set(SessionListingDestination $destination, array $posted): void
    {
        $recordId = $destination->plugin->recordId ?? throw new \LogicException('A destination is a plugin on record.');
        $this->connections->connection()->transaction(function () use ($recordId, $posted): void {
            // The plugin's row is held first, so two settings at once are written one after the other.
            PluginRecord::query()->whereKey($recordId)->lockForUpdate()->first();
            foreach (ProgramType::cases() as $type) {
                $wanted = $posted[$type->value] ?? throw new \LogicException("A default is given for {$type->value}.");
                $row = SessionPublisherDefault::query()->where('plugin_id', $recordId)->where('program_type', $type->value)->lockForUpdate()->first();
                if ($row === null) {
                    (new SessionPublisherDefault(['plugin_id' => $recordId, 'program_type' => $type, 'posted' => $wanted]))->save();
                } elseif ($row->posted !== $wanted) {
                    $row->posted = $wanted;
                    $row->save();
                }
            }
        });
    }
}
