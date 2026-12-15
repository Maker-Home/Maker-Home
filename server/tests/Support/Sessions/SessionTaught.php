<?php

declare(strict_types=1);

namespace Tests\Support\Sessions;

use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Sessions\SessionPlaceInput;
use Database\Fixtures\SessionFixture;
use Psr\Clock\ClockInterface;

/**
 * A published session coming up, taught by one person, made through the events part: for a test outside
 * the events part that needs a person who teaches (docs/design.md EVT-11, SEC-2).
 */
final readonly class SessionTaught
{
    /**
     * @param  SetUpForSessions  $ground  The category and the program.
     * @param  SessionFixture  $sessions  Makes the class.
     * @param  SessionInstructors  $instructors  Names who teaches it.
     * @param  ProgramInstructors  $programInstructors  Puts them on its program's list of instructors first.
     * @param  ClockInterface  $clock  The time now, for its start.
     * @param  SessionRepository  $repository  Cancels a class.
     */
    public function __construct(
        private SetUpForSessions $ground,
        private SessionFixture $sessions,
        private SessionInstructors $instructors,
        private ProgramInstructors $programInstructors,
        private ClockInterface $clock,
        private SessionRepository $repository,
    ) {}

    /**
     * A class three days from now that the person teaches.
     *
     * @param  Person  $person  Who teaches it.
     *
     * @throws \LogicException When the programs part refuses to list them or the events part to name them.
     */
    public function by(Person $person): Session
    {
        $program = $this->ground->twoPriceProgram($this->sessions->money(1000), $this->sessions->money(2000), $this->sessions->money(0));

        return $this->sessions->event('A class', [$this->ground->category()], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The parking lot'), $this->clock->now()->modify('+3 days'), ['programId' => $program->id], instructors: [$person]);
    }

    /**
     * A class three days from now that the person teaches, canceled since.
     *
     * @param  Person  $person  Who teaches it.
     *
     * @throws \LogicException When the events part refuses to cancel it.
     */
    public function canceledBy(Person $person): Session
    {
        $canceled = $this->repository->cancel($this->by($person), 'The room flooded.');
        if (! $canceled instanceof Session) {
            throw new \LogicException('The events part refused to cancel the class.');
        }

        return $canceled;
    }

    /**
     * A private class three days from now that the person teaches: never published, and counted as any
     * other class is.
     *
     * @param  Person  $person  Who teaches it.
     *
     * @throws \LogicException When the programs part refuses to list them or the events part to name them.
     */
    public function privateBy(Person $person): Session
    {
        $program = $this->ground->twoPriceProgram($this->sessions->money(1000), $this->sessions->money(2000), $this->sessions->money(0));
        $session = $this->sessions->event('A private class', [$this->ground->category()], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The parking lot'), $this->clock->now()->modify('+3 days'), ['programId' => $program->id, 'private' => true], publish: false);

        return $this->named($session, $person);
    }

    /**
     * A published session three days from now with no program and nobody registering for it, which the person
     * hosts: it has no roster to take.
     *
     * @param  Person  $person  Who hosts it.
     *
     * @throws \LogicException When the events part refuses to name them.
     */
    public function hostedWithoutRegistration(Person $person): Session
    {
        $session = $this->sessions->event('A meetup', [$this->ground->category()], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The parking lot'), $this->clock->now()->modify('+3 days'), ['registration' => SessionRegistration::None]);

        return $this->named($session, $person);
    }

    /**
     * Name a person on a session, put on its program's list first where its program is a class: a session of
     * an event names its hosts from the whole roll (CERT-11).
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who teaches it.
     *
     * @throws \LogicException When the programs part refuses to list them or the events part to name them.
     */
    private function named(Session $session, Person $person): Session
    {
        $program = (new Program)->newQuery()->whereKey($session->program_id)->firstOrFail();
        if (($program->isClass() && $this->programInstructors->add(null, $program, $person) !== true) || $this->instructors->set($session, [$person]) !== true) {
            throw new \LogicException('The program\'s list or the events part refused who teaches the event.');
        }

        return $session;
    }
}
