<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Enums\Sessions\ProgramType;
use App\Models\Programs\Program;
use App\Models\SessionListings\SessionListing;
use App\Models\Sessions\Session;
use App\Support\SessionListings\SessionListingDestination;

/**
 * Whether a session is posted to a destination (docs/design.md EVT-13, EVT-38): the one answer to it. A repeat is
 * posted as its run is, by the first session of the run. What whoever manages the session chose for the destination
 * stands where it is set; otherwise the destination's default for the session's type, a class or an event;
 * otherwise it is posted. Publishing writes what is in force then onto each listing of the run, so a later
 * change of a default leaves a session already published as it is.
 */
final readonly class SessionListingOptions
{
    /**
     * @param  SessionPublisherDefaultRepository  $defaults  Each destination's default by type of session.
     */
    public function __construct(private SessionPublisherDefaultRepository $defaults) {}

    /**
     * Whether the session is posted to the destination.
     *
     * @param  Session  $session  The session, or any session of its run.
     * @param  SessionListingDestination  $destination  The destination.
     */
    public function postsTo(Session $session, SessionListingDestination $destination): bool
    {
        return $destination->plugin->recordId === null || $this->postsAt($session, $destination->plugin->recordId);
    }

    /**
     * Whether the session is posted to the destination a plugin's row key names, whatever the plugin's state.
     *
     * @param  Session  $session  The session, or any session of its run.
     * @param  int  $pluginRecordId  The destination's plugin's row key.
     */
    public function postsAt(Session $session, int $pluginRecordId): bool
    {
        $chosen = SessionListing::query()
            ->where('session_id', $session->first_of_run_session_id ?? $session->id)
            ->where('plugin_id', $pluginRecordId)
            ->value('chosen_posted');

        return is_bool($chosen) ? $chosen : $this->defaults->posts($pluginRecordId, self::typeOf($session));
    }

    /**
     * The type of a session: its program's (EVT-1).
     *
     * @param  Session  $session  The session.
     */
    public static function typeOf(Session $session): ProgramType
    {
        $type = Program::query()->whereKey($session->program_id)->value('type');

        return $type instanceof ProgramType ? $type : throw new \LogicException('A session names a program that is on record.');
    }
}
