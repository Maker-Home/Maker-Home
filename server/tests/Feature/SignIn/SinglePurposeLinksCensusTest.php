<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\PersonMerger;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Models\People\Person;
use App\Models\SignIn\LinkExchange;
use App\Models\SignIn\SignInSession;
use App\Models\SignIn\SinglePurposeLink;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Seams\SinglePurposeLinkKinds;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $this->assertSame(['address' => true, 'person_id' => true], $nullable);
        $checks = collect(DB::select("SELECT conname FROM pg_constraint WHERE conname IN ('sign_in_sessions_person_or_address', 'single_purpose_links_person_or_address')"))->pluck('conname')->sort()->values()->all();
        $this->assertSame(['sign_in_sessions_person_or_address', 'single_purpose_links_person_or_address'], $checks);
    }

    public function test_a_merge_moves_the_person_a_link_was_sent_to_and_the_link_still_works(): void
    {
        $kept = $this->people->person(42);
        $merged = $this->people->person(42);
        // The record stands apart from the person a link for it went to, as a case does from its payer.
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static fn (string $id): ?LinkSubject => $id === $kept->public_id ? new LinkSubject($kept, $merged) : null);
        $this->app->make(SinglePurposeLinkKinds::class)->own(SinglePurposeLinkKind::PayOverdue, static fn (string $id): bool => true);
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkKind::PayOverdue, $kept->public_id);
        $this->assertIsString($secret);
        $link = (new SinglePurposeLink)->newQuery()->where('fingerprint', SinglePurposeLinkService::fingerprint($secret))->firstOrFail();
        $this->assertSame($merged->id, $link->person_id);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, (new SinglePurposeLink)->newQuery()->whereKey($link->id)->value('person_id'));
        $this->assertSame(1, $this->entries('singlePurposeLink', $link->public_id, 'updated'));
        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201);
        $this->assertSame($kept->id, (new SignInSession)->newQuery()->where('kind', 'link')->orderByDesc('id')->value('person_id'));
    }
}
