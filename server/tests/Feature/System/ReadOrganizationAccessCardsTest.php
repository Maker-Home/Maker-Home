<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareType;
use App\Models\Hardware\Hardware;
use App\Services\Audit\MigrationWindow;
use App\Services\Hardware\CredentialTypesColumn;
use App\Services\Hardware\HardwareService;
use App\Support\ActedBy;
use App\Support\Hardware\SetUpStarted;
use Database\Fixtures\AccessBenchFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\FakeActorContext;

/**
 * Whether the organization's hardware reads access cards, on its read (docs/design.md MEM-22, ACC-18,
 * ACC-24): false with no hardware, true once a piece that is not retired reads cards, false where the
 * only such piece is retired or every piece reads codes alone; one statement, whatever the number of
 * hardware; false, and still answered, while the migration that keeps what each piece reads is pending;
 * and the samples' bench reader reads cards. Each test runs in a transaction it takes back, with
 * the hardware other tests left retired, so it sees only its own.
 */
final class ReadOrganizationAccessCardsTest extends SystemTestCase
{
    public function test_with_no_hardware_it_says_none_reads_cards(): void
    {
        $this->alone(function (): void {
            $this->assertFalse($this->readsAccessCards());
        });
    }

    public function test_a_reader_that_reads_cards_makes_it_true(): void
    {
        $this->alone(function (): void {
            $this->add([AccessCredentialType::Badge, AccessCredentialType::AccessCard]);

            $this->assertTrue($this->readsAccessCards());
        });
    }

    public function test_where_the_only_reader_of_cards_is_retired_it_is_false(): void
    {
        $this->alone(function (): void {
            $reader = $this->add([AccessCredentialType::AccessCard]);
            $this->assertTrue($this->readsAccessCards());

            $this->assertInstanceOf(Hardware::class, $this->app->make(HardwareService::class)->retire($reader));

            $this->assertFalse($this->readsAccessCards());
        });
    }

    public function test_readers_of_codes_alone_make_it_false(): void
    {
        $this->alone(function (): void {
            $this->add(AccessCredentialType::codes());
            $this->add([AccessCredentialType::PrintedCode]);

            $this->assertFalse($this->readsAccessCards());
        });
    }

    public function test_the_read_asks_one_statement_of_the_hardware_however_many_there_are(): void
    {
        $this->alone(function (): void {
            $this->readsAccessCards();
            $none = $this->statements();
            foreach ([[AccessCredentialType::Badge], [AccessCredentialType::AccessCard], AccessCredentialType::cases()] as $types) {
                $this->add($types);
            }
            $three = $this->statements();

            $this->assertSame(count($none), count($three), 'The read costs the same with three pieces as with none.');
            $this->assertCount(1, array_filter($three, static fn (string $statement): bool => str_contains($statement, '"hardware"')), 'One statement asks of the hardware.');
        });
    }

    public function test_while_the_column_of_what_each_piece_reads_is_pending_none_reads_cards_and_the_read_answers(): void
    {
        $this->alone(function (): void {
            $this->add([AccessCredentialType::AccessCard]);
            $this->assertTrue($this->readsAccessCards());

            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE hardware DROP COLUMN credential_types');
            });
            $this->app->forgetInstance(CredentialTypesColumn::class);
            // A route keeps the controller it made, so it is made again and asks the column afresh, as a new process would.
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }

            $this->assertFalse($this->readsAccessCards());
        });
        $this->app->forgetInstance(CredentialTypesColumn::class);
    }

    public function test_the_samples_bench_reader_reads_cards(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->app->make(AccessBenchFixture::class)->bench();
        $bench = (new Hardware)->newQuery()->where('name', AccessBenchFixture::KEY_NAME)->whereNull('retired_at')->orderByDesc('id')->first();
        $this->assertNotNull($bench);

        $this->alone(function (): void {
            $this->assertTrue($this->readsAccessCards());
        }, $bench->id);
    }

    /**
     * Run a test's steps in a transaction that is taken back, with every piece of hardware on file retired
     * but the one named.
     *
     * @param  \Closure(): void  $steps  The test's steps.
     * @param  ?int  $keep  The id of a piece left as it is.
     */
    private function alone(\Closure $steps, ?int $keep = null): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        DB::beginTransaction();
        try {
            $service = $this->app->make(HardwareService::class);
            foreach ((new Hardware)->newQuery()->whereNull('retired_at')->where('id', '<>', $keep ?? 0)->get() as $piece) {
                $this->assertInstanceOf(Hardware::class, $service->retire($piece));
            }
            $steps();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Add a reader that reads these types.
     *
     * @param  list<AccessCredentialType>  $types  What it reads.
     */
    private function add(array $types): Hardware
    {
        $added = $this->app->make(HardwareService::class)->add('A reader', HardwareType::Reader, ActedBy::system(), null, $types);
        $this->assertInstanceOf(SetUpStarted::class, $added);

        return $added->hardware;
    }

    /**
     * What the organization's read answers for whether any hardware reads cards.
     */
    private function readsAccessCards(): bool
    {
        $answer = $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->json('readsAccessCards');
        $this->assertIsBool($answer);

        return $answer;
    }

    /**
     * The statements the organization's read asks.
     *
     * @return list<string>
     */
    private function statements(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->readsAccessCards();

            return array_map(static fn (array $query): string => (string) $query['query'], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }
}
