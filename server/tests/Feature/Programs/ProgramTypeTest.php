<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramType;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;

/**
 * A program's type (docs/design.md EVT-1): a program is a class or an event for good; an event takes none of
 * what a class alone has, a pay arrangement, whether reviews are asked and its list of instructors among it,
 * each refused with notAClass, and answers none of it; a class always asks the
 * agreements; a session is made under its program, its name, text and
 * seats read from the program and none stored on it; and the list of programs keeps to the type asked.
 */
final class ProgramTypeTest extends ProgramsTestCase
{
    public function test_a_program_is_made_a_class_or_an_event_and_keeps_its_type(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView]);

        $session = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'Open night '.$this->unknownId()->value, 'agreementsAsked' => false], $this->making($as))->assertStatus(201);
        $this->assertSame('event', $session->json('type'));
        $stored = (new Program)->newQuery()->where('public_id', $session->json('id'))->sole();
        $this->assertSame(['event', false, false], [$stored->type->value, $stored->agreements_asked, $stored->reviews_asked]);

        $this->callOperationFromRead('POST', '/api/v1/programs', ['name' => 'No type'], $this->making($as))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('PATCH', '/api/v1/programs/'.$session->json('id'), ['type' => 'class'], [...$as, 'If-Match' => (string) $session->headers->get('ETag')])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(ProgramType::EventProgram, (new Program)->newQuery()->whereKey($stored->id)->sole()->type, 'Its type is never changed.');
    }

    public function test_an_event_is_refused_what_a_class_alone_has_and_a_class_always_asks_the_agreements(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView]);

        $refused = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'Meetup '.$this->unknownId()->value, 'rosterScope' => 'notCompleted', 'reviewsAsked' => true], $this->making($as))->assertStatus(422);
        $this->assertSame(['notAClass', ['rosterScope', 'reviewsAsked']], [$refused->json('error.code'), array_keys((array) $refused->json('error.fields'))]);
        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Lathe '.$this->unknownId()->value, 'agreementsAsked' => false], $this->making($as))
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(0, (new Program)->newQuery()->where('name', 'like', 'Meetup %')->count(), 'Nothing is made where it refuses.');
    }

    public function test_an_event_is_refused_reviews_asked_sent_at_all_and_answers_none_of_a_class_s_fields(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::EventsDemandView, Permission::MoneyPersonEarningView]);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'Shared supper '.$this->unknownId()->value], $this->making($as))->assertStatus(201);
        $tag = ['If-Match' => (string) $made->headers->get('ETag')];

        foreach ([null, false] as $sent) {
            $refused = $this->callOperation('PATCH', '/api/v1/programs/'.$made->json('id'), ['reviewsAsked' => $sent], [...$as, ...$tag])->assertStatus(422);
            $this->assertSame(['notAClass', ['reviewsAsked']], [$refused->json('error.code'), array_keys((array) $refused->json('error.fields'))], 'Sent at all, '.var_export($sent, true).' included, it is refused.');
        }
        $read = $this->callOperation('GET', '/api/v1/programs/'.$made->json('id'), headers: $as)->assertOk()->json();
        foreach (['instructorCount', 'needsMoreInstructors', 'instructorCertification', 'grantedCertifications', 'requiredCertifications', 'refreshedCertifications', 'payArrangement', 'rosterType', 'rosterTypeDeclared', 'rosterScope', 'instructorEditableFields', 'demand'] as $field) {
            $this->assertArrayNotHasKey($field, $read, $field.' is a class\'s alone.');
        }
        $class = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Lathe '.$this->unknownId()->value], $this->making($as))->assertStatus(201)->json();
        foreach (['instructorCount', 'needsMoreInstructors', 'grantedCertifications', 'requiredCertifications', 'refreshedCertifications', 'rosterType', 'demand'] as $field) {
            $this->assertArrayHasKey($field, $class, $field.' is given for a class.');
        }
    }

    public function test_an_event_s_list_of_instructors_is_refused_and_so_is_a_removal_from_it(): void
    {
        [$person, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramInstructorView, Permission::EventsProgramInstructorDelete, Permission::CertificationsCertificationHoldingRevoke]);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'Swap meet '.$this->unknownId()->value], $this->making($as))->assertStatus(201);

        $this->callOperation('GET', '/api/v1/programs/'.$made->json('id').'/instructors', headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'notAClass');
        $this->callOperation('DELETE', '/api/v1/programs/'.$made->json('id').'/instructors/'.$person->public_id, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'notAClass');
    }

    public function test_an_event_is_refused_a_pay_arrangement(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::MoneyPayArrangementEdit]);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'Workday '.$this->unknownId()->value], $this->making($as))->assertStatus(201);
        $session = (string) $made->json('id');

        $this->callOperation('PUT', '/api/v1/programs/'.$session.'/payArrangement', ['type' => 'none'], [...$as, 'If-Match' => (string) $made->headers->get('ETag')])->assertStatus(422)->assertJsonPath('error.code', 'notAClass');
    }

    public function test_a_session_is_made_under_its_program_and_reads_the_programs_facts(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView, Permission::EventsSessionCreate, Permission::EventsSessionView]);
        $area = $this->app->make(AreaFixture::class)->area('Area one');
        $program = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'Sample night', 'description' => 'Bring a game.', 'seats' => 12, 'agreementsAsked' => false], $this->making($as))->assertStatus(201);
        $start = CarbonImmutable::now()->addDays(7)->startOfHour();

        $made = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->json('id').'/sessions', [
            'place' => ['type' => 'area'],
            'startsAt' => $start->format(DATE_ATOM),
            'endsAt' => $start->addHours(2)->format(DATE_ATOM),
            'areas' => [['areaId' => $area->id]],
            'note' => 'Upstairs this time.',
        ], [...$as, 'Idempotency-Key' => 'session-'.$this->unknownId()->value])->assertStatus(201);

        $this->assertSame(['Sample night', 'event', $program->json('id'), 'Upstairs this time.', false], [$made->json('title'), $made->json('type'), $made->json('program.id'), $made->json('note'), $made->json('agreementsAsked')]);
        $stored = (new Session)->newQuery()->where('public_id', $made->json('id'))->sole();
        $this->assertSame([null, null, null], [$stored->title, $stored->description, $stored->seat_limit], 'A session coming stores none of its program\'s facts.');
        $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->json('id').'/sessions', ['title' => 'Mine', 'startsAt' => $start->format(DATE_ATOM)], [...$as, 'Idempotency-Key' => 'session-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(1, DB::table('sessions')->where('program_id', $stored->program_id)->count());
    }

    public function test_the_list_of_programs_keeps_to_the_type_asked(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramView]);
        $word = $this->unknownId()->value;
        $class = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Typed lathe '.$word], $this->making($as))->assertStatus(201);
        $event = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'Typed night '.$word], $this->making($as))->assertStatus(201);

        $ids = fn (?string $type): array => array_column((array) $this->callOperation('GET', '/api/v1/programs?search='.$word.($type === null ? '' : '&type='.$type), headers: $as)->assertOk()->json('items'), 'id');
        $this->assertSame([[$class->json('id')], [$event->json('id')]], [$ids('class'), $ids('event')]);
        $this->assertEqualsCanonicalizing([$class->json('id'), $event->json('id')], $ids(null), 'Left out, both types are listed.');
    }
}
