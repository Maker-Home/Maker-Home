<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SessionRequests\SessionRequestsFrom;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramCategory;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;
use App\Support\SessionRequests\SessionRequestSettings;
use App\Support\Sessions\ProgramDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Who reads a program (docs/design.md EVT-17, EVT-1, EVT-2, PRM-15): an admin who holds the permission for
 * every program reads each, retired ones too, every field; a person signed in reads, by the list and by the
 * list, the programs they can come to, a program for everyone always and a program for members as a member,
 * without what a session's registrations open or the certification its instructors hold, and reads any
 * program not retired by its id. A retired program is refused to the relationship. A visitor, a key alone and
 * a token issued for one record never reach one through it: a visitor lists and reads every program not
 * retired whole, a program for members too, but for what concerns its instructors (POR-8). The list is kept to a category (EVT-29). Each program carries its next session and what it is to the caller's person, worked out by
 * the decision asking itself takes, and the list is filtered in the query, a page in a fixed number of
 * statements. A reader by the relationship is told what a program requires and grants, is refused its
 * instructors as any permission is refused, and a personal token is told it may not ask. A key that
 * manages programs is given back what it sets.
 */
final class ProgramReadersTest extends SessionRequestsTestCase
{
    public function test_a_member_lists_the_programs_they_can_come_to_and_a_nonmember_reads_a_program_for_members_by_its_id(): void
    {
        $everyone = $this->program();
        $members = $this->ground->membersProgram($this->money(0));
        [, $nonmember] = $this->signedIn();
        [$memberPerson, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $personal] = $this->signedInWithPersonalToken(person: $memberPerson);

        $this->assertSame([$everyone->id], $this->listedAmong($nonmember, [$everyone->id, $members->id]));
        $this->assertSame([$everyone->id, $members->id], $this->listedAmong($member, [$everyone->id, $members->id]));
        $read = $this->callOperation('GET', '/api/v1/programs/'.$everyone->id, headers: $nonmember)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertRespondsAsDeclared($read);
        $this->callOperation('GET', '/api/v1/programs/'.$members->id, headers: $member)->assertStatus(200)->assertJsonPath('whoCanCome.audience', 'members');
        $this->callOperation('GET', '/api/v1/programs/'.$members->id, headers: $nonmember)->assertStatus(200)->assertJsonPath('whoCanCome.audience', 'members');

        // A member's personal token reads what the member reads.
        $this->assertSame([$everyone->id, $members->id], $this->listedAmong($personal, [$everyone->id, $members->id]));
        $this->callOperation('GET', '/api/v1/programs/'.$everyone->id, headers: $personal)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/programs/'.$members->id, headers: $personal)->assertStatus(200)->assertJsonPath('whoCanCome.audience', 'members');
    }

    public function test_a_visitor_lists_and_reads_every_program_whole_but_for_its_instructors(): void
    {
        $everyone = $this->taught($this->program());
        $members = $this->ground->membersProgram($this->money(0));
        $session = $this->classOf($everyone, 4);
        $membersSession = $this->classOf($members, 6);
        $idle = $this->ground->membersProgram($this->money(0));
        [, $viewer] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramInstructorView]);

        $listed = $this->callOperation('GET', '/api/v1/programs')->assertStatus(200);
        $this->assertRespondsAsDeclared($listed);
        $items = [];
        // Every page, since a run's other tests leave programs of their own.
        foreach ($this->listedItems([]) as $item) {
            $items[(string) $item['id']] = $item;
        }
        $read = (array) $this->callOperation('GET', '/api/v1/programs/'.$everyone->id)->assertStatus(200)->json();
        $readMembers = $this->callOperation('GET', '/api/v1/programs/'.$members->id)->assertStatus(200);
        $this->assertRespondsAsDeclared($readMembers);
        $whole = (array) $this->callOperation('GET', '/api/v1/programs/'.$everyone->id, headers: $viewer)->assertStatus(200)->json();
        foreach ([[$items[$everyone->id], $session], [$read, $session], [$items[$members->id], $membersSession], [(array) $readMembers->json(), $membersSession]] as [$answer, $next]) {
            $this->assertSame($next->public_id, $answer['nextSession']['id'] ?? null);
            foreach (['description', 'descriptionText', 'pricingLevels', 'whoCanCome', 'categories', 'needsMoreInstructors', 'grantedCertifications', 'documents'] as $given) {
                $this->assertArrayHasKey($given, $answer);
            }
            foreach (['access', 'instructorCertification', 'instructorCount', 'demand', 'payArrangement', 'taxClasses', 'rosterType', 'rosterTypeDeclared', 'rosterScope', 'instructorEditableFields', 'yours'] as $leftOut) {
                $this->assertArrayNotHasKey($leftOut, $answer);
            }
        }
        foreach (['access', 'instructorCertification', 'rosterType', 'rosterScope', 'instructorEditableFields'] as $adminsOwn) {
            $this->assertArrayHasKey($adminsOwn, $whole);
        }
        $this->assertSame('members', $items[$members->id]['whoCanCome']['audience']);
        // A filter keeps the programs for members as it keeps the rest.
        $this->assertSame([$everyone->id, $members->id], $this->listedAmong([], [$everyone->id, $members->id, $idle->id], '&scheduled=true'));
    }

    public function test_the_list_is_kept_to_a_category_and_a_category_that_names_nothing_lists_nothing(): void
    {
        $category = $this->ground->category('Woodshop');
        $named = $this->program();
        $other = $this->program();
        DB::transaction(fn (): ProgramCategory => $this->stored(ProgramCategory::class)->create(['program_id' => $this->stored(Program::class)->where('public_id', $named->id)->value('id'), 'category_id' => $category->key]));
        [, $as] = $this->signedIn();

        $this->assertSame([$named->id], $this->listedAmong($as, [$named->id, $other->id], '&categoryId='.$category->id));
        $this->assertSame([], $this->listedAmong($as, [$named->id, $other->id], '&categoryId='.$this->unknownId()->value));
        $this->assertSame([['id' => $category->id, 'name' => $category->name]], ApiTestCase::withoutTags($this->itemOf($as, $named->id)['categories']));
    }

    public function test_a_reader_by_the_relationship_is_given_neither_what_registrations_open_nor_the_instructors_certification_and_a_roles_holder_is_given_both(): void
    {
        $program = $this->taught($this->program());
        [, $reader] = $this->signedIn();
        [, $viewer] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramInstructorView]);

        $read = (array) $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $reader)->assertStatus(200)->json();
        $listed = $this->itemOf($reader, $program->id);
        $whole = (array) $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $viewer)->assertStatus(200)->json();

        foreach ([$read, $listed] as $answer) {
            $this->assertArrayNotHasKey('access', $answer);
            $this->assertArrayNotHasKey('instructorCertification', $answer);
            $this->assertArrayHasKey('grantedCertifications', $answer);
        }
        $this->assertArrayHasKey('access', $whole);
        $this->assertArrayHasKey('instructorCertification', $whole);
        $this->assertArrayHasKey('access', $this->itemOf($viewer, $program->id));
        $this->callOperation('GET', '/api/v1/programs/'.$program->id.'/instructors', headers: $reader)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/programs/'.$program->id.'/instructors', headers: $viewer)->assertStatus(200);
    }

    public function test_a_retired_program_is_read_by_a_role_and_refused_to_the_relationship(): void
    {
        $retired = $this->program();
        $programs = $this->app->make(Programs::class);
        $programs->retire($programs->record($retired->id) ?? throw new \LogicException('The program is on record.'));
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $viewer] = $this->signedIn([Permission::EventsProgramView]);

        $this->callOperation('GET', '/api/v1/programs/'.$retired->id, headers: $viewer)->assertStatus(200)->assertJsonPath('id', $retired->id);
        $refused = $this->callOperation('GET', '/api/v1/programs/'.$retired->id, headers: $member)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($this->callOperation('GET', '/api/v1/programs/'.$this->unknownId()->value, headers: $member)->assertStatus(404)->json('error'), $refused->json('error'));
        $this->assertSame([], $this->listedAmong($member, [$retired->id]));
    }

    public function test_a_key_alone_and_a_token_issued_for_one_record_never_reach_a_program_through_its_audience(): void
    {
        $program = $this->program();
        $person = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();
        $record = new ProgramForAudience($this->stored(Program::class)->where('public_id', $program->id)->firstOrFail());
        $permissions = $this->app->make(Authorizer::class);
        $link = new Caller(CredentialType::Link, $person->publicId(), $this->unknownId(), [TokenScope::ManageRegistrationLink]);
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());

        foreach ([$link, $key] as $caller) {
            $this->assertNotTrue($permissions->checkRecord($caller, Permission::EventsProgramMineView, $record));
            $this->assertSame([], $permissions->listGrantingRelationships($caller, Permission::EventsProgramMineView, $record));
        }
        $this->assertTrue($permissions->checkRecord($this->app->make(CallerFixture::class)->caller($person), Permission::EventsProgramMineView, $record));
        // A key alone without the permission is answered as a visitor is, and never through the audience.
        $keyHeaders = $this->key([]);
        $this->callOperation('GET', '/api/v1/programs', headers: $keyHeaders)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $keyHeaders)->assertStatus(200)->assertJsonMissingPath('rosterType');
        // A key given the permission reads every program, and has no person to be answered as.
        $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $this->key([Permission::EventsProgramView]))->assertStatus(200)->assertJsonPath('yours', null);
    }

    public function test_yours_says_whether_asking_would_be_taken_with_the_words_asking_would_refuse_with(): void
    {
        $open = $this->program();
        $asked = $this->program();
        $coming = $this->program();
        $this->classOf($coming);
        $members = $this->ground->membersProgram($this->money(0));
        [$person, $as] = $this->signedIn();
        $made = (string) $this->ask($person, ['programId' => $asked->id], $as)->assertStatus(201)->json('id');

        $this->assertSame(['sessionRequest' => null, 'mayRequest' => true, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => false], ApiTestCase::withoutTags($this->yoursOf($open, $as)));
        $yours = $this->yoursOf($asked, $as);
        $this->assertSame([$made, 'open', false], [$yours['sessionRequest']['id'] ?? null, $yours['sessionRequest']['status'] ?? null, $yours['mayRequest']]);
        foreach ([$asked, $coming] as $refused) {
            $yours = $this->yoursOf($refused, $as);
            $refusal = $this->ask($person, ['programId' => $refused->id], $as)->json('error');
            $this->assertFalse($yours['mayRequest']);
            $this->assertSame([$refusal['code'], $refusal['message']], [$yours['missing']['code'] ?? null, $yours['missing']['words'] ?? null]);
        }
        $this->assertSame('alreadyRequested', $this->yoursOf($asked, $as)['missing']['code'] ?? null);
        $this->assertSame('sessionScheduled', $this->yoursOf($coming, $as)['missing']['code'] ?? null);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $this->assertSame(['sessionRequest' => null, 'mayRequest' => true, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => true], ApiTestCase::withoutTags($this->yoursOf($members, $member)));

        // Outside the people who may ask: where only members may, a nonmember is told so of a program for everyone.
        $this->settings->set(SessionRequestSettings::CLASS_REQUESTS_FROM, SessionRequestsFrom::Members->value);
        $yours = $this->yoursOf($open, $as);
        $refusal = $this->ask($person, ['programId' => $open->id], $as)->assertStatus(403)->json('error');
        $this->assertSame([false, 'audienceExcludes', $refusal['message']], [$yours['mayRequest'], $yours['missing']['code'] ?? null, $yours['missing']['words'] ?? null]);
        $this->assertSame(['sessionRequest' => null, 'mayRequest' => true, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => true], ApiTestCase::withoutTags($this->yoursOf($open, $member)));
    }

    public function test_the_next_class_is_the_coming_published_class_that_starts_first_and_the_list_filters_on_it(): void
    {
        $two = $this->program();
        $later = $this->classOf($two, 9);
        $sooner = $this->classOf($two, 4);
        $none = $this->program();
        $this->classOf($none, 3, publish: false);
        $this->classOf($none, 3, publish: false, private: true);
        $this->classOf($none, start: CarbonImmutable::now()->subMinutes(30)->toDateTimeImmutable());
        $canceled = $this->classOf($none, 2);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The instructor is ill.'));
        [, $as] = $this->signedIn();

        $next = $this->itemOf($as, $two->id)['nextSession'];
        $this->assertSame([$sooner->public_id, $two->name], [$next['id'] ?? null, $next['title'] ?? null]);
        $this->assertNotSame($later->public_id, $next['id'] ?? null);
        $this->assertArrayNotHasKey('nextSession', $this->itemOf($as, $none->id));
        $this->callOperation('GET', '/api/v1/programs/'.$two->id, headers: $as)->assertJsonPath('nextSession.id', $sooner->public_id);
        $this->assertSame([$two->id], $this->listedAmong($as, [$two->id, $none->id], '&scheduled=true'));
        $this->assertSame([$none->id], $this->listedAmong($as, [$two->id, $none->id], '&scheduled=false'));
    }

    public function test_the_lists_pages_are_whole_when_programs_for_members_are_left_out(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramEdit]);
        // The eight share a word of their own, and the pages are searched by it, so they hold this test's
        // programs alone whatever programs other tests of the run left.
        $word = $this->unknownId()->value;
        $kept = [];
        $left = [];
        for ($made = 0; $made < 4; $made++) {
            $left[] = $this->ground->membersProgram($this->money(0))->id;
            $kept[] = $this->program()->id;
        }
        foreach ([...$left, ...$kept] as $index => $program) {
            $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['name' => sprintf('Program %02d %s', $index, $word)], $admin)->assertStatus(200);
        }
        [, $as] = $this->signedIn();

        $seen = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/programs?limit=2&search='.$word.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $items = (array) $response->json('items');
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
            if ($cursor !== null) {
                $this->assertCount(2, $items, 'A page before the last is full.');
            }
            foreach ($items as $item) {
                $seen[] = (string) ((array) $item)['id'];
            }
        } while ($cursor !== null);

        $this->assertSame([], array_values(array_intersect($left, $seen)));
        $this->assertSame($kept, array_values(array_intersect($kept, $seen)));
    }

    public function test_a_page_of_ten_programs_is_read_in_the_statements_of_a_page_of_three(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        [$person, $as] = $this->signedIn();
        // The twelve share a word of their own, and the pages are searched by it, so they hold this test's
        // programs alone whatever programs other tests of the run left, and none of them leads another's list.
        $word = $this->unknownId()->value;
        for ($made = 0; $made < 12; $made++) {
            $program = $this->program();
            $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['name' => sprintf('Program %02d %s', $made, $word)], $admin)->assertStatus(200);
            if ($made % 3 === 0) {
                $this->classOf($program, 3 + $made);
            } elseif ($made % 3 === 1) {
                $this->ask($person, ['programId' => $program->id], $as)->assertStatus(201);
            }
        }

        $three = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/programs?limit=3&search='.$word, headers: $as)->assertStatus(200));
        $ten = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/programs?limit=10&search='.$word, headers: $as)->assertStatus(200));
        $page = (array) $this->callOperation('GET', '/api/v1/programs?limit=10&search='.$word, headers: $as)->json('items');

        $this->assertCount(10, $page);
        $this->assertGreaterThan(0, count(array_filter($page, static fn (mixed $item): bool => is_array($item) && ($item['nextSession'] ?? null) !== null)));
        $this->assertGreaterThan(0, count(array_filter($page, static fn (mixed $item): bool => is_array($item) && is_array($item['yours']) && $item['yours']['sessionRequest'] !== null)));
        $this->assertSame($three, $ten);
    }

    public function test_the_instructors_list_is_refused_to_every_reader_by_the_relationship_as_its_contract_declares_and_each_refusal_is_counted(): void
    {
        $everyone = $this->program();
        $members = $this->ground->membersProgram($this->money(0));
        [$nonmemberPerson, $nonmember] = $this->signedIn();
        [$memberPerson, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        foreach ([[$nonmemberPerson, $nonmember], [$memberPerson, $member]] as [$person, $as]) {
            foreach ([$everyone, $members] as $program) {
                $before = $this->refusalsCountedFor($person);
                $refused = $this->callOperation('GET', '/api/v1/programs/'.$program->id.'/instructors', headers: $as)->assertStatus(403)
                    ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsProgramInstructorView->value);
                $this->assertRespondsAsDeclared($refused);
                $this->assertSame($before + 1, $this->refusalsCountedFor($person), 'A refusal of the list is counted as any permission\'s.');
            }
        }
        [, $viewer] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramInstructorView]);
        $this->callOperation('GET', '/api/v1/programs/'.$members->id.'/instructors', headers: $viewer)->assertStatus(200);
    }

    public function test_a_members_personal_token_is_told_it_may_ask_and_asks(): void
    {
        $open = $this->program();
        [$person] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $personal] = $this->signedInWithPersonalToken(person: $person);

        $this->assertTrue($this->yoursOf($open, $personal)['mayRequest']);
        $this->ask($person, ['programId' => $open->id], $personal)->assertStatus(201);
    }

    public function test_another_persons_open_request_is_nothing_to_the_caller(): void
    {
        $program = $this->program();
        [$asker, $askerAs] = $this->signedIn();
        $this->ask($asker, ['programId' => $program->id], $askerAs)->assertStatus(201);
        [, $other] = $this->signedIn();
        [, $admin] = $this->sessionsAdmin();

        foreach ([$other, $admin] as $as) {
            $this->assertSame(['sessionRequest' => null, 'mayRequest' => true, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => false], ApiTestCase::withoutTags($this->yoursOf($program, $as)));
        }
        $this->assertNotNull($this->yoursOf($program, $askerAs)['sessionRequest']);
    }

    public function test_a_reader_by_the_relationship_is_told_what_a_program_requires_and_grants_as_a_class_of_it_names_them(): void
    {
        $program = $this->program();
        [, $keeper] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $shop = (string) $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Shop safety '.$this->unknownId()->value], $keeper)->assertStatus(201)->json('id');
        $saw = (string) $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Saw '.$this->unknownId()->value, 'programId' => $program->id], $keeper)->assertStatus(201)->json('id');
        $gone = (string) $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Gone '.$this->unknownId()->value, 'programId' => $program->id], $keeper)->assertStatus(201)->json('id');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['requiredCertificationIds' => [$shop]], $keeper)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$gone, headers: $keeper)->assertStatus(200);
        [, $nonmember] = $this->signedIn();
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        foreach ([$nonmember, $member] as $as) {
            $read = (array) $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $as)->assertStatus(200)->json();
            $listed = $this->itemOf($as, $program->id);
            foreach ([$read, $listed] as $answer) {
                $this->assertSame([$shop], array_column((array) $answer['requiredCertifications'], 'id'));
                $this->assertSame([$saw], array_column((array) $answer['grantedCertifications'], 'id'), 'One deleted is left out.');
                $this->assertStringStartsWith('Saw ', (string) (((array) $answer['grantedCertifications'])[0]['name'] ?? ''));
            }
        }
    }

    public function test_a_key_that_manages_programs_alone_is_given_back_what_it_sets(): void
    {
        $program = $this->taught($this->program());

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['name' => 'Renamed '.$this->unknownId()->value], $this->key([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]))->assertStatus(200);

        $this->assertArrayHasKey('access', (array) $changed->json());
        $this->assertArrayHasKey('instructorCertification', (array) $changed->json());
    }

    /**
     * The refusals for a missing permission counted against a person (SEC-28).
     *
     * @param  Person  $person  The person.
     */
    private function refusalsCountedFor(Person $person): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', 'person:'.$person->public_id)->sum('count');
    }

    /**
     * The ids among some that the list gives a caller, in the list's order, every page read.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  list<string>  $among  The program ids looked for.
     * @param  string  $query  More of the query.
     * @return list<string>
     */
    private function listedAmong(array $as, array $among, string $query = ''): array
    {
        $ids = [];
        foreach ($this->listedItems($as, $query) as $item) {
            if (in_array($item['id'], $among, true)) {
                $ids[] = (string) $item['id'];
            }
        }
        $order = array_flip($among);
        usort($ids, static fn (string $one, string $other): int => $order[$one] <=> $order[$other]);

        return $ids;
    }

    /**
     * One program as the list gives it to a caller.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  string  $id  The program's id.
     * @return array<string, mixed>
     */
    private function itemOf(array $as, string $id): array
    {
        foreach ($this->listedItems($as) as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        $this->fail('The program is not listed.');
    }

    /**
     * Every program the list gives a caller.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  string  $query  More of the query.
     * @return list<array<string, mixed>>
     */
    private function listedItems(array $as, string $query = ''): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/programs?limit=200'.$query.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                /** @var array<string, mixed> $item */
                $items[] = $item;
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $items;
    }

    /**
     * What a program is to the caller, as reading it by its id answers.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  array<string, string>  $as  Who calls.
     * @return array{sessionRequest: ?array<string, mixed>, mayRequest: bool, missing: ?array<string, mixed>}
     */
    private function yoursOf(ProgramDetails $program, array $as): array
    {
        /** @var array{sessionRequest: ?array<string, mixed>, mayRequest: bool, missing: ?array<string, mixed>} */
        return (array) $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $as)->assertStatus(200)->json('yours');
    }

    /**
     * A key that calls alone, given some permissions, and the header that names it.
     *
     * @param  list<Permission>  $permissions  What it is given; none for one that may read every session and nothing of the programs.
     * @return array<string, string>
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions === [] ? [Permission::EventsSessionView, Permission::EventsSessionPublisherView] : $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }

    /**
     * A program with one instructor, so it names the certification its instructors hold (CERT-11), which a
     * program with none leaves out.
     *
     * @param  ProgramDetails  $program  The program.
     */
    private function taught(ProgramDetails $program): ProgramDetails
    {
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->stored(Program::class)->where('public_id', $program->id)->sole(), $this->people->person()));

        return $program;
    }
}
