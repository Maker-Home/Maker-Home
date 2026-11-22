<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRelationships;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Services\Audit\SensitiveReads;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The one decider of whether a reading of a person's fields is recorded (docs/design.md AUD-2): never
 * for the person themselves, never when nothing is shown, and otherwise whenever a class shown is one no
 * relationship of the caller's to the person shows; readPerson and listAuditEntries both ask it.
 */
final class SensitiveReadsTest extends TestCase
{
    /**
     * Each relationship, the class shown, and whether the reading is recorded.
     *
     * @return array<string, array{0: list<Relationship>, 1: list<VisibilityClass>, 2: bool}>
     */
    public static function readings(): array
    {
        return [
            'the person themselves, even of a class only an admin sees' => [[Relationship::Own], [VisibilityClass::Admin], false],
            'nothing shown' => [[], [], false],
            'no relationship, a name' => [[], [VisibilityClass::Name], true],
            'a payer, the name and account' => [[Relationship::Payer], [VisibilityClass::Name, VisibilityClass::Account], false],
            'a payer, the profile too' => [[Relationship::Payer], [VisibilityClass::Name, VisibilityClass::Profile], true],
            'a household adult, the account' => [[Relationship::HouseholdAdult], [VisibilityClass::Account], false],
            'a household adult, the profile' => [[Relationship::HouseholdAdult], [VisibilityClass::Profile], true],
            'a household member under 18, the name' => [[Relationship::HouseholdUnder18], [VisibilityClass::Name], false],
            'a household member under 18, the account' => [[Relationship::HouseholdUnder18], [VisibilityClass::Account], true],
            'a guardian, the profile' => [[Relationship::Guardian], [VisibilityClass::Profile], false],
            'a guardian, the age' => [[Relationship::Guardian], [VisibilityClass::Age], true],
            'a child, the profile' => [[Relationship::Child], [VisibilityClass::Profile], false],
            'a child, the money' => [[Relationship::Child], [VisibilityClass::Money], true],
            'a queue role, the name' => [[Relationship::QueueRole], [VisibilityClass::Name], true],
            'an audience, the name' => [[Relationship::Audience], [VisibilityClass::Name], true],
            'a scope subject, the name' => [[Relationship::ScopeSubject], [VisibilityClass::Name], true],
        ];
    }

    /**
     * @param  list<Relationship>  $relationships  The caller's relationships to the person.
     * @param  list<VisibilityClass>  $shown  The classes shown.
     */
    #[DataProvider('readings')]
    public function test_a_reading_is_recorded_exactly_when_a_class_shown_is_one_no_relationship_shows(array $relationships, array $shown, bool $recorded): void
    {
        $this->app->instance(PersonRelationships::class, new readonly class($relationships) implements PersonRelationships
        {
            /**
             * @param  list<Relationship>  $relationships  What every caller holds to every person.
             */
            public function __construct(private array $relationships) {}

            /**
             * The relationships given.
             *
             * @param  Person  $caller  The caller's person.
             * @param  Person  $subject  The person.
             * @return list<Relationship>
             */
            #[\Override]
            public function between(Person $caller, Person $subject): array
            {
                return $this->relationships;
            }

            /**
             * The relationships given, to each person asked of.
             *
             * @param  PublicId  $callerPersonId  The caller.
             * @param  list<Person>  $subjects  The people.
             * @return array<int, list<Relationship>>
             */
            #[\Override]
            public function betweenMany(PublicId $callerPersonId, array $subjects): array
            {
                $answers = [];
                foreach ($subjects as $subject) {
                    $answers[$subject->id] = $this->relationships;
                }

                return $answers;
            }

            /**
             * Nobody: a reading is decided by the relationships that hold to the one person shown, and
             * this test asks for no list of the people near a caller.
             *
             * @param  PublicId  $callerPersonId  The caller.
             * @return list<Person>
             */
            #[\Override]
            public function near(PublicId $callerPersonId): array
            {
                return [];
            }
        });
        $actors = $this->app->make(ActorContext::class);
        $person = $actors->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $reader = $actors->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $ids = $this->app->make(PublicIdGenerator::class);
        $caller = new Caller(CredentialType::Token, $reader->publicId(), $ids->next(), [TokenScope::Everything]);
        $readings = $this->app->make(SensitiveReads::class);
        $before = DB::table('audit_entries')->where('record_public_id', $person->public_id)->where('type', 'sensitiveRead')->count();

        $answered = $readings->isRecorded($caller, $person, $shown);
        $wrote = $actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => $readings->record($caller, $person, $shown)));

        $this->assertSame($recorded, $answered);
        $this->assertSame($recorded, $wrote);
        $this->assertSame($before + ($recorded ? 1 : 0), DB::table('audit_entries')->where('record_public_id', $person->public_id)->where('type', 'sensitiveRead')->count());
    }

    public function test_a_caller_with_no_person_is_recorded_for_any_class_shown(): void
    {
        $actors = $this->app->make(ActorContext::class);
        $person = $actors->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->app->make(PublicIdGenerator::class)->next());

        $this->assertTrue($this->app->make(SensitiveReads::class)->isRecorded($key, $person, [VisibilityClass::Name]));
    }
}
