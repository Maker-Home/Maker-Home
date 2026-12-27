<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Services\Agreements\AskedAgreements;
use App\Services\Certifications\Certifications;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentRepository;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionInstructors;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Documents\DocumentChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Database\Fixtures\DocumentFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * Whom an agreement is asked of: whoever may read it as its audience, one person or a batch alike (AGR-4, CNT-7,
 * P6).
 */
final class AskedAgreementsTest extends RegistrationsTestCase
{
    /** Days a certification is valid. */
    private const int VALIDITY_DAYS = 30;

    /** Days before the end of validity that renewal opens. */
    private const int RENEWAL_OPENS_DAYS = 5;

    /** Days after the end of validity a certification can still be renewed. */
    private const int RENEWABLE_DAYS = 10;

    private AskedAgreements $asked;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->asked = $this->app->make(AskedAgreements::class);
    }

    public function test_each_agreement_is_asked_of_whoever_may_read_it_one_person_and_a_batch_alike(): void
    {
        $documents = $this->app->make(DocumentFixture::class);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Stewards '.$this->ids->next()->value, []));
        $certification = $this->certification();
        $programDetails = $this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(800));
        $session = $this->sessions->twoPriceClass($this->ground->area(), $this->category, $programDetails, $this->at(10));
        $agreements = [
            'everyone' => $documents->document(),
            'role' => $documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)),
            'certification' => $documents->document(new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id)),
            'members' => $documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            'program' => $documents->document(new PeopleSetChoice(PeopleSetKey::ProgramRegistrants)),
            'completers' => $documents->document(new PeopleSetChoice(PeopleSetKey::CompletedProgram, $programDetails->id)),
        ];
        $program = $this->app->make(Programs::class)->record($programDetails->id);
        $this->assertInstanceOf(Program::class, $program);
        $this->assertNull(DB::transaction(fn (): mixed => $this->app->make(AttachedDocuments::class)->setOnProgram($program, [$agreements['program']])));

        $admin = $this->people->withSignIn();
        $member = $this->member(null);
        $nonmember = $this->people->person();
        $roleHolder = $this->people->person();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($roleHolder, $role, null, ActedBy::system()));
        $current = $this->holderSince($certification, 0);
        $renewable = $this->holderSince($certification, self::VALIDITY_DAYS + 3);
        $lapsed = $this->holderSince($certification, self::VALIDITY_DAYS + self::RENEWABLE_DAYS);
        $registered = $this->member(null);
        $this->registrations->byAdmin($session, $registered, $admin);
        $canceled = $this->member(null);
        $this->registrations->canceled($this->registrations->byAdmin($session, $canceled, $admin), $canceled);
        $instructor = $this->app->make(SessionInstructors::class)->of([$session])[$session->id][0];
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $this->registrations->byAdmin($session, $minor, $admin);
        // Each person, and the agreements asked of them beside the one for everyone.
        $cases = [
            'a member' => [$member, ['members']],
            'a nonmember' => [$nonmember, []],
            'a holder of the role' => [$roleHolder, ['role']],
            'a holder of the certification' => [$current, ['certification']],
            'a holder who can still renew' => [$renewable, ['certification']],
            'a holder whose certification lapsed' => [$lapsed, []],
            'a registrant of the program' => [$registered, ['members', 'program']],
            'a registrant who canceled' => [$canceled, ['members']],
            'an instructor of the program' => [$instructor, ['program']],
            'the guardian of a registrant under 18' => [$guardian, ['program']],
        ];
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $all = array_values($agreements);
        $batch = $this->asked->ofEach(array_map(static fn (array $case): Person => $case[0], array_values($cases)), $all);

        foreach ($cases as $who => [$person, $names]) {
            $expected = ['everyone', ...$names];
            $this->assertSame($expected, $this->names($agreements, $this->asked->of($person, $all, $now)), "{$who}, one at a moment.");
            $this->assertSame($expected, $this->names($agreements, array_values(array_filter($all, static fn (Document $agreement): bool => $batch[$person->id][$agreement->id]))), "{$who}, in a batch.");
        }
        $this->assertSame(['everyone'], $this->names($agreements, $this->asked->of(null, $all, $now)), 'A person not on record is asked only what is for everyone.');
    }

    public function test_an_agreement_for_everyone_is_asked_of_a_batch_with_no_read(): void
    {
        $documents = $this->app->make(DocumentFixture::class);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Stewards '.$this->ids->next()->value, []));
        $agreements = [
            $documents->document(),
            $documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)),
            $documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            $documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            $documents->document(new PeopleSetChoice(PeopleSetKey::ProgramRegistrants)),
        ];
        $people = [];
        for ($made = 0; $made < 50; $made++) {
            $people[] = $this->people->person();
        }

        // A first read loads what a process reads once; it is not counted.
        $this->asked->ofEach([$people[0]], $agreements);
        $this->assertNotSame([], $this->statementsOf(fn (): array => $this->asked->ofEach($people, $agreements)), 'Agreements for sets read who is in them.');

        $this->assertSame([], $this->statementsOf(fn (): array => $this->asked->ofEach($people, [$agreements[0]])), 'An agreement for everyone reads nothing.');
    }

    public function test_a_narrowed_audience_stops_asking_at_once_and_a_widened_one_asks_at_once(): void
    {
        $agreement = $this->app->make(DocumentFixture::class)->document();
        $nonmember = $this->people->person();
        $member = $this->member(null);
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $this->assertSame([$agreement], $this->asked->of($nonmember, [$agreement], $now));

        $this->setAudience($agreement, new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->assertSame([], $this->asked->of($nonmember, [$agreement], $now), 'Narrowed: no longer asked of a nonmember.');
        $this->assertSame([$agreement], $this->asked->of($member, [$agreement], $now), 'Still asked of a member.');
        $this->assertSame([$nonmember->id => [$agreement->id => false], $member->id => [$agreement->id => true]], $this->asked->ofEach([$nonmember, $member], [$agreement]));

        $this->setAudience($agreement, null);
        $this->assertSame([$agreement], $this->asked->of($nonmember, [$agreement], $now), 'Widened: asked again.');
    }

    /**
     * The names of some agreements, in their order.
     *
     * @param  array<string, Document>  $named  The agreements, by name.
     * @param  list<Document>  $agreements  Some of them.
     * @return list<string>
     */
    private function names(array $named, array $agreements): array
    {
        $byKey = [];
        foreach ($named as $name => $agreement) {
            $byKey[$agreement->id] = $name;
        }

        return array_map(static fn (Document $agreement): string => $byKey[$agreement->id], $agreements);
    }

    /**
     * Set who a document is for, through the documents' own change.
     *
     * @param  Document  $document  The document.
     * @param  ?PeopleSetChoice  $audience  The set; null for everyone.
     */
    private function setAudience(Document $document, ?PeopleSetChoice $audience): void
    {
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($document, new DocumentChange(true, $audience), null));
    }

    /**
     * A person granted a certification some days ago.
     *
     * @param  Certification  $certification  The certification.
     * @param  int  $daysAgo  How many days before now it was granted.
     */
    private function holderSince(Certification $certification, int $daysAgo): Person
    {
        $person = $this->people->person();
        $now = CarbonImmutable::now();
        $this->travelTo($now->subDays($daysAgo));
        $grants = $this->app->make(CertificationRepository::class);
        $this->assertTrue(DB::transaction(static fn (): mixed => $grants->grant(null, $person, $grants->findForUpdate($certification->id) ?? $certification)));
        $this->travelTo($now);

        return $person;
    }

    /**
     * A certification with a validity period and a time to renew after it.
     */
    private function certification(): Certification
    {
        return DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(new CertificationDetails('Certification '.$this->ids->next()->value, '', null, self::VALIDITY_DAYS, self::RENEWAL_OPENS_DAYS, self::RENEWABLE_DAYS, [RenewalMethod::Grant], null, null)));
    }

    /**
     * The statements some work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @return list<string>
     */
    private function statementsOf(\Closure $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $statements = array_map(static fn (array $query): string => (string) $query['query'], DB::getQueryLog());
        DB::disableQueryLog();

        return $statements;
    }
}
