<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionResources;
use App\Support\ActedBy;
use App\Support\Sessions\CalendarViewer;
use Illuminate\Support\Facades\DB;

/**
 * A class keeps an instructor who is no longer certified to teach its program, and its admin's answer
 * says who (docs/design.md CERT-11, CERT-6, CERT-9): an instructor whose holding of the program's
 * instructor certification expired or was revoked is named, one whose holding counts is not, an event of
 * no program names nobody, and the rows of a page of events are answered in the same statements however many
 * it holds.
 */
final class InstructorsNotCertifiedTest extends SessionsTestCase
{
    public function test_an_instructor_whose_holding_expired_or_was_revoked_is_named_and_one_whose_holding_counts_is_not(): void
    {
        [, $as] = $this->admin();
        $session = $this->aClass();
        $revoked = $this->people->person();
        $expired = $this->people->person();
        $this->onProgramList($session, [$revoked, $expired]);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$revoked, $expired]));
        $this->assertSame([], $this->notCertified($session, $as), 'Both are certified while their holdings count.');
        $this->shorten($session, 10);
        $this->app->make(CertificationHoldings::class)->revoke($this->holdingOf($session, $revoked), ActedBy::system(), 'No longer teaches safely.');
        $this->assertSame([$revoked->public_id], $this->notCertified($session, $as));

        $this->travelTo(now()->addDays(12));
        $counts = $this->people->person();
        $this->onProgramList($session, [$counts]);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$revoked, $expired, $counts]));
        [, $as] = $this->admin();

        $this->assertEqualsCanonicalizing([$revoked->public_id, $expired->public_id], $this->notCertified($session, $as), 'The class keeps them, and says which are not certified now.');
        $general = $this->sessions->event('A meetup', [$this->ground->category()], self::elsewhere(), $this->at(30), publish: false);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($general, [$expired]));
        $this->assertSame([], $this->notCertified($general, $as), 'An event of no program names nobody.');
    }

    public function test_a_page_of_events_is_answered_in_the_same_statements_however_many_it_holds(): void
    {
        $pages = [];
        foreach ([2, 5] as $count) {
            $pages[$count] = [];
            for ($i = 0; $i < $count; $i++) {
                $session = $this->aClass();
                $teacher = $this->people->person();
                $revoked = $this->people->person();
                $this->onProgramList($session, [$teacher, $revoked]);
                $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$teacher, $revoked]));
                $this->app->make(CertificationHoldings::class)->revoke($this->holdingOf($session, $revoked), ActedBy::system(), 'No longer teaches safely.');
                $pages[$count][] = $this->fresh($session);
            }
        }
        $resources = $this->app->make(SessionResources::class);
        $resources->calendar($pages[2], new CalendarViewer(null), everySession: true);
        $resources->calendar($pages[5], new CalendarViewer(null), everySession: true);

        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $counts = [];
        foreach ($pages as $count => $sessions) {
            $statements = 0;
            $managed = $resources->calendar($sessions, new CalendarViewer(null), everySession: true);
            $counts[$count] = $statements;
            $this->assertCount(1, $managed[0]->instructorsNotCertified ?? [], 'One of each class\'s two instructors is no longer certified.');
        }
        $this->assertSame($counts[2], $counts[5], 'The same statements for two events as for five, as the rows of a list.');
    }

    /**
     * A session of a program of its own, a few weeks off.
     */
    private function aClass(): Session
    {
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));

        return $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(40), ['programId' => $program->id]);
    }

    /**
     * Give a class's program's instructor certification a validity period of some days, renewal opening on
     * its last day.
     *
     * @param  Session  $session  The class.
     * @param  int  $days  The days.
     */
    private function shorten(Session $session, int $days): void
    {
        $certification = $this->certificationOf($session);
        DB::transaction(static function () use ($certification, $days): void {
            $certification->validity_days = $days;
            $certification->renewal_opens_days = 1;
            $certification->save();
        });
    }

    /**
     * A class's program's instructor certification.
     *
     * @param  Session  $session  The class.
     */
    private function certificationOf(Session $session): Certification
    {
        return $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($session->program_id)->value('instructor_certification_id'))->firstOrFail();
    }

    /**
     * A person's holding of a class's program's instructor certification.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The person.
     */
    private function holdingOf(Session $session, Person $person): CertificationHolding
    {
        return $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $this->certificationOf($session)->id)->firstOrFail();
    }

    /**
     * The instructors not certified now, as an admin reads the session.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The admin's headers.
     * @return list<string>
     */
    private function notCertified(Session $session, array $as): array
    {
        /** @var list<string> */
        return (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('instructorsNotCertified');
    }
}
