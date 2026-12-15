<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Announces a change of what a program's classes show of it (docs/design.md EVT-1, EVT-13, EVT-38): its
 * name, its description or its picture, which every session of it shows as its own. Each session of the program
 * that is published, not canceled and not yet ended is announced `session.changed` once, naming
 * the fields as an event's change names them (`title`, `description`, `picture`), so each place it is
 * posted takes the change as it takes any change of the event. A class that is over or canceled, and a
 * draft, is announced nothing. A change of these is no move, so nobody registered is told. It is called
 * inside the change, so a change undone announces nothing.
 */
final readonly class ProgramSessionChanges
{
    /** What a change of the program's name is named, as a session's title is. */
    public const string TITLE = 'title';

    /** What a change of the program's description is named. */
    public const string DESCRIPTION = 'description';

    /** What a change of the program's picture is named. */
    public const string PICTURE = 'picture';

    /**
     * @param  HookAnnouncer  $hooks  Announces each class's change.
     * @param  ClockInterface  $clock  Which classes are yet to end.
     */
    public function __construct(
        private HookAnnouncer $hooks,
        private ClockInterface $clock,
    ) {}

    /**
     * Announce a change of a program to each of its classes that still shows it.
     *
     * @param  Program  $program  The program.
     * @param  list<string>  $fields  The fields changed; none announces nothing.
     */
    public function announce(Program $program, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $now = CarbonImmutable::instance($this->clock->now())->format('Y-m-d H:i:s.uP');
        $sessions = Session::query()->where('program_id', $program->id)->whereNotNull('published_at')->whereNull('canceled_at')
            ->where('ends_at', '>', $now)
            ->orderBy('id')->pluck('public_id');
        foreach ($sessions as $publicId) {
            $this->hooks->announce(HookName::SessionChanged, ['sessionId' => (string) $publicId], $fields);
        }
    }
}
