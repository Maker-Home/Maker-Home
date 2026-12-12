<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\PersonMerger;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\SignIn\LinkExchange;
use App\Models\SignIn\SignInSession;
use App\Models\SignIn\SinglePurposeLink;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The single-purpose links' records pass the audit census (docs/design.md AUD-9, R51), a session may name
 * an address and no person but never neither, and a merge moves the person a link was sent to, through
 * the audit path (MEM-14).
 */
final class SinglePurposeLinksCensusTest extends SignInTestCase
{
    /** The records. */
    private const array MODELS = [SinglePurposeLink::class, LinkExchange::class, SignInSession::class];

    /** The record tables. */
    private const array TABLES = ['single_purpose_links', 'link_exchanges', 'sign_in_sessions'];

    public function test_every_link_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_link_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_session_names_a_person_or_an_address_and_a_link_one_of_them_alone(): void
    {
        $nullable = [];
        foreach (Schema::getColumns('sign_in_sessions') as $column) {
            if (in_array($column['name'], ['person_id', 'address'], true)) {
                $nullable[$column['name']] = $column['nullable'];
            }
        }
        ksort($nullable);
        $this->assertSame(['address' => true, 'person_id' => true], ApiTestCase::withoutTags($nullable));
        $checks = collect(DB::select("SELECT conname FROM pg_constraint WHERE conname IN ('sign_in_sessions_person_or_address', 'single_purpose_links_person_or_address')"))->pluck('conname')->sort()->values()->all();
        $this->assertSame(['sign_in_sessions_person_or_address', 'single_purpose_links_person_or_address'], $checks);
    }

    public function test_the_database_lets_only_a_links_session_stand_for_an_address_and_never_with_a_person(): void
    {
        $person = $this->people->person();
        // A browser's and a personal token's with an address and no person, and a link's with both.
        foreach ([
            ['type' => SignInSessionType::Browser, 'person_id' => null, 'address' => 'someone@example.org'],
            ['type' => SignInSessionType::PersonalToken, 'person_id' => null, 'address' => 'someone@example.org'],
            ['type' => SignInSessionType::Link, 'person_id' => $person->id, 'address' => 'someone@example.org'],
        ] as $details) {
            $this->assertThrows(static fn (): mixed => DB::transaction(static fn (): bool => self::sessionWith($details)->save()), QueryException::class, 'sign_in_sessions_person_or_address');
        }
        $this->assertTrue(DB::transaction(static fn (): bool => self::sessionWith(['type' => SignInSessionType::Link, 'person_id' => null, 'address' => 'someone@example.org'])->save()), 'A link\'s session stands for an address.');
    }

    public function test_a_merge_moves_the_person_a_link_was_sent_to_and_the_link_still_works(): void
    {
        $kept = $this->people->person(42);
        $merged = $this->people->person(42);
        // The record stands apart from the person a link for it went to, as a case does from its payer. The
        // recovery part registers its own cases at boot; the test's stand-in takes their place.
        $this->swap(LinkSubjects::class, new LinkSubjects);
        $this->swap(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinkRepository::class);
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static fn (string $id): ?LinkSubject => $id === $kept->public_id ? new LinkSubject($kept, $merged) : null);
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, static fn (string $id): bool => true);
        $secret = $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::PayOverdue, $kept->public_id);
        $this->assertIsString($secret);
        $link = (new SinglePurposeLink)->newQuery()->where('fingerprint', SinglePurposeLinkService::fingerprint($secret))->firstOrFail();
        $this->assertSame($merged->id, $link->person_id);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, (new SinglePurposeLink)->newQuery()->whereKey($link->id)->value('person_id'));
        $this->assertSame(1, $this->entries('singlePurposeLink', $link->public_id, 'updated'));
        $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);
        $this->assertSame($kept->id, (new SignInSession)->newQuery()->where('type', 'link')->orderByDesc('id')->value('person_id'));
    }

    /**
     * A session that ends in an hour, with the facts a case gives.
     *
     * @param  array{type: SignInSessionType, person_id: ?int, address: ?string}  $details  Its type, person and address.
     */
    private static function sessionWith(array $details): SignInSession
    {
        return new SignInSession([
            ...$details,
            'name' => null,
            'device' => 'A test',
            'made_from_address' => '198.51.100.7',
            'password_proven_at' => null,
            'emailed_link_proven_at' => null,
            'authenticator_code_proven_at' => null,
            'passkey_proven_at' => null,
            'development_sign_in_proven_at' => null,
            'expires_at' => now()->addHour(),
            'ended_at' => null,
            'end_reason' => null,
        ]);
    }
}
