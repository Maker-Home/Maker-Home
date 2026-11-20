<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Events\ReadManagedEvent;
use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * An event as the admins' read gives it to the caller, built again under its row's lock, for the check of a
 * write's `If-Match` (docs/design.md API-26, ADM-1): what {@see ReadManagedEvent} answers, and nothing to a
 * caller the read would refuse ({@see ReadPermission}), asked for the event as the read's steps ask it, who
 * so drew no version: a caller who may keep the tax table and not read every event sets an
 * event's lines apart with no tag.
 */
final readonly class EventRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names an event. */
    public const string PARAMETER = 'eventId';

    /**
     * @param  EventAnswers  $answers  The read's answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay, as the read asks it.
     * @param  ReadPermission  $reads  Whether the caller reaches the event by the permission the read declares.
     */
    public function __construct(
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the event the path names, and answer it as its read would; nothing where the read would refuse
     * the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the event among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?ManagedEvent
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Event || ! $this->reads->holdsFor($caller, ReadManagedEvent::class, $named)) {
            return null;
        }
        $locked = Event::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->answers->managed([$locked], $this->audiences->viewerOf($caller), $caller)[0];
    }
}
