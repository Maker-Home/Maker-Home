<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Memberships\MembershipDays;
use App\Services\Programs\ProgramInstructors;
use App\Services\Registrations\RegistrationResources;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use Illuminate\Support\Facades\DB;

/**
 * What a registration rests on and which registrations are linked to it, where the pages read it from a
 * list (docs/design.md CERT-5, EVT-7): what a session answers of the caller's own registration and the
 * list of a person's registrations carry both, each linked one with how it is linked, as the
 * registration's own read does; the roster's row carries them to an
 * admin who reads it whole and not to an instructor; and a page of the roster costs as many statements
 * however many of its registrations rest on another.
 */
final class RestsOnInListsTest extends OnItsWayTestCase
{
    public function test_an_events_answer_of_the_callers_own_and_the_list_of_their_registrations_carry_both(): void
    {
        [$safety, $earlier, $later] = $this->chain();
        $member = $this->member();
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $resting = $this->registrations->registered($later, $member)->registrations[0];
        [, $as] = $this->signedIn(person: $member);
        $title = $this->app->make(SessionRepository::class)->rulesOf($earlier)->title;

        $this->callOperation('GET', '/api/v1/sessions/'.$later->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours.registration.restsOn', [['certification' => ['id' => $safety->public_id, 'name' => $safety->name], 'registration' => ['id' => $seat->public_id, 'session' => ['id' => $earlier->public_id, 'name' => $title], 'endsOn' => $this->endsOn($earlier)]]])
            ->assertJsonPath('yours.registration.linked.0.id', $seat->public_id)->assertJsonPath('yours.registration.linked.0.link', 'thisRestsOn')->assertJsonCount(1, 'yours.registration.linked');
        $this->callOperation('GET', '/api/v1/sessions/'.$earlier->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours.registration.restsOn', [])
            ->assertJsonPath('yours.registration.linked.0.id', $resting->public_id)->assertJsonPath('yours.registration.linked.0.session.id', $later->public_id)->assertJsonPath('yours.registration.linked.0.link', 'restsOnThis');
        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items');
        $byId = array_column($items, null, 'id');
        $this->assertSame($seat->public_id, $byId[$resting->public_id]['restsOn'][0]['registration']['id']);
        $this->assertSame($resting->public_id, $byId[$seat->public_id]['linked'][0]['id']);
        $this->assertSame([['id' => $seat->public_id, 'link' => 'thisRestsOn']], self::withoutTags(array_map(static fn (array $one): array => ['id' => $one['id'], 'link' => $one['link']], $byId[$resting->public_id]['linked'])));
    }

    public function test_the_rosters_row_carries_both_to_an_admin_who_reads_it_whole(): void
    {
        [$safety, $earlier, $later] = $this->chain();
        $member = $this->member();
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $resting = $this->registrations->registered($later, $member)->registrations[0];
        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRosterView]);

        $this->callOperation('GET', '/api/v1/sessions/'.$later->public_id.'/registrations', headers: $admin)->assertStatus(200)
            ->assertJsonPath('items.0.id', $resting->public_id)
            ->assertJsonPath('items.0.restsOn.0.certification.id', $safety->public_id)
            ->assertJsonPath('items.0.restsOn.0.registration.id', $seat->public_id)
            ->assertJsonPath('items.0.linked.0.id', $seat->public_id)->assertJsonPath('items.0.linked.0.link', 'thisRestsOn');
        $this->callOperation('GET', '/api/v1/sessions/'.$earlier->public_id.'/registrations', headers: $admin)->assertStatus(200)
            ->assertJsonPath('items.0.restsOn', [])
            ->assertJsonPath('items.0.linked.0.id', $resting->public_id)->assertJsonPath('items.0.linked.0.link', 'restsOnThis');
    }

    public function test_an_instructors_row_carries_neither(): void
    {
        [, $earlier, $later] = $this->chain();
        $member = $this->member();
        $this->registrations->registered($earlier, $member);
        $this->registrations->registered($later, $member);
        $teacher = $this->people->withSignIn();
        $this->teach($later, $teacher);
        [, $as] = $this->signedIn(person: $teacher);

        $row = (array) $this->callOperation('GET', '/api/v1/sessions/'.$later->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items.0');

        $this->assertArrayNotHasKey('restsOn', $row);
        $this->assertArrayNotHasKey('linked', $row);
    }

    public function test_a_page_of_ten_costs_as_many_statements_however_many_of_them_rest_on_another(): void
    {
        [$safety, $earlier, $few] = $this->chain();
        $many = $this->classOf($this->program(requires: $safety), 12);
        $fewPage = $this->rosterOf($few, $earlier, $safety, 2);
        $manyPage = $this->rosterOf($many, $earlier, $safety, 8);
        $resources = $this->app->make(RegistrationResources::class);
        $resources->registrants($few, $fewPage);

        $this->assertSame(
            $this->statementsOf(static fn (): mixed => $resources->registrants($few, $fewPage)),
            $this->statementsOf(static fn (): mixed => $resources->registrants($many, $manyPage)),
        );
        $this->assertCount(8, array_filter($resources->registrants($many, $manyPage), static fn (mixed $row): bool => $row->restsOn !== []), 'Eight of the many rest on the earlier class.');
    }

    /**
     * An earlier session whose program grants a certification, and a later session whose program requires it.
     *
     * @return array{0: Certification, 1: Session, 2: Session}
     */
    private function chain(): array
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);

        return [$safety, $this->classOf($earlierProgram, 3), $this->classOf($this->program(requires: $safety), 10)];
    }

    /**
     * Ten members registered for a later session, so many of them on a seat in the earlier session and the
     * rest holding the certification already.
     *
     * @param  Session  $later  The later session.
     * @param  Session  $earlier  The earlier session.
     * @param  Certification  $safety  What the earlier gives and the later requires.
     * @param  int  $resting  How many rest on the earlier session.
     * @return list<Registration> Their registrations for the later session.
     */
    private function rosterOf(Session $later, Session $earlier, Certification $safety, int $resting): array
    {
        $registrations = [];
        for ($one = 0; $one < 10; $one++) {
            $member = $this->member();
            if ($one < $resting) {
                $this->registrations->registered($earlier, $member);
            } else {
                $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($member, $safety, $this->app->make(MembershipDays::class)->today()));
            }
            $registrations[] = $this->registrations->registered($later, $member)->registrations[0];
        }

        return $registrations;
    }

    /**
     * Make a person teach a class, put on its program's list of instructors first.
     *
     * @param  Session  $session  The class.
     * @param  Person  $teacher  Who teaches it.
     */
    private function teach(Session $session, Person $teacher): void
    {
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->programRecordOf($session), $teacher));
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$teacher]));
    }

    /**
     * The record of a class's program.
     *
     * @param  Session  $session  The class.
     */
    private function programRecordOf(Session $session): Program
    {
        $program = $this->stored(Program::class)->whereKey($session->program_id)->sole();
        $this->assertInstanceOf(Program::class, $program);

        return $program;
    }

    /**
     * The day a session ends, where the organization is.
     *
     * @param  Session  $session  The class.
     */
    private function endsOn(Session $session): string
    {
        $book = $this->app->make(SessionRepository::class);

        return $this->app->make(MembershipDays::class)->dayOf($session->ends_at);
    }

    /**
     * How many statements a piece of work ran.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $work();

        return $count;
    }
}
