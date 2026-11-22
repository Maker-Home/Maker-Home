<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Enums\Integrations\PluginState;
use App\Jobs\ReadIn\ReadOutsideSales;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Plugins\Square\SquareSdk;
use Plugins\Square\SquareTerms;
use Plugins\Square\Tests\RecordedSquare;
use Plugins\Square\Tests\SquareHarness;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\Integrations\MovingClock;
use Tests\Support\MemoryLogger;

/**
 * The sales the Square plugin reports, read in by the daily job as the core reads them (docs/design.md
 * PAY-61, PAY-62, P7): a sale Square answers again in a later run is not written a second time, and a sale
 * read again on the other channel keeps the channel it was first read on, with a warning that carries no
 * secret and nothing of the card. Square is recorded, and nothing leaves the process.
 */
final class SquareOutsideSaleReadingTest extends IntegrationsTestCase
{
    /** Square's API, recorded. */
    private RecordedSquare $square;

    /** The clock the recorded Square makes its payments by. */
    private MovingClock $squareClock;

    /** The log the core writes, which a test reads. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->squareClock = new MovingClock($this->now());
        $this->square = new RecordedSquare($this->squareClock);
        // The plugin's own HTTP client would reach Square; it is given the recorded one instead, and waits nothing between two tries.
        $this->app->instance(SquareSdk::class, new SquareSdk($this->square->http, null, static function (int $microseconds): void {}));
    }

    public function test_a_sale_square_answers_again_in_a_later_run_is_not_written_a_second_time(): void
    {
        $key = $this->square();
        $installed = $this->now();
        $this->squareClock->advance(86_400);
        $sale = $this->square->registerSale(2_140, 140);
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $this->runJob();
        $this->assertSame(1, $this->salesOf($key, $sale), 'The first run writes the sale.');

        $changed = $installed->modify('+3 days');
        $this->square->payments[$sale]['updated_at'] = SquareTerms::timeText($changed);
        $asked = count($this->square->requests());
        Carbon::setTestNow(Carbon::instance($installed->modify('+4 days')));
        $this->runJob();

        $byChange = array_filter(array_slice($this->square->requests(), $asked), static fn (Request $request): bool => str_contains($request->url(), '/v2/payments?') && str_contains($request->url(), 'location_id='.RecordedSquare::REGISTER_LOCATION) && str_contains($request->url(), 'updated_at_begin_time='));
        $this->assertNotSame([], $byChange, 'The second run asks Square for the payments changed in its period, and Square answers the sale again.');
        $this->assertSame(1, $this->salesOf($key, $sale), 'The sale met again is not written a second time.');
        $this->assertSame(0, DB::table('outside_sale_refunds')->join('outside_sales', 'outside_sales.id', '=', 'outside_sale_refunds.outside_sale_id')->where('outside_sales.plugin_id', $key)->count(), 'Nothing was given back of it, so no refund is written.');
        $this->assertSame([], $this->warnings(), 'It was answered as it was written, so nothing differs.');
    }

    public function test_a_sale_read_again_on_the_other_channel_keeps_its_first_channel_and_warns_without_a_secret_or_the_card(): void
    {
        $key = $this->square();
        $installed = $this->now();
        $this->squareClock->advance(86_400);
        $sale = $this->square->registerSale(2_140, 140);
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $this->runJob();

        $this->square->payments[$sale]['application_details'] = ['square_product' => 'INVOICES', 'application_id' => RecordedSquare::INVOICES_APPLICATION_ID];
        $this->square->payments[$sale]['updated_at'] = SquareTerms::timeText($installed->modify('+3 days'));
        Carbon::setTestNow(Carbon::instance($installed->modify('+4 days')));
        $this->runJob();

        $this->assertSame(['register'], DB::table('outside_sales')->where('plugin_id', $key)->where('company_reference', $sale)->pluck('channel')->all(), 'The sale is written once and keeps the channel it was first read on.');
        $warnings = $this->warnings();
        $this->assertCount(1, $warnings, 'A warning says the sale read again differs.');
        $this->assertSame(['channel'], $warnings[0]['context']['values'], 'It names the channel alone.');
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach ([RecordedSquare::TOKEN, SquareHarness::SIGNATURE_KEY, '411111', 'sq-1-RecordedFingerprintOfTheSampleCard', 'VISA', '"1111"'] as $never) {
            $this->assertStringNotContainsString($never, $logged, 'No secret and nothing of the card is logged.');
        }
    }

    /**
     * Put a plugin folder of this test's own in use, the Square plugin under a name no other test shares,
     * with complete settings, reading the register's location. The run's one database keeps every earlier
     * test's plugins and marks, so each test reads its own.
     *
     * @return int Its row key.
     */
    private function square(): int
    {
        $manifest = json_decode((string) file_get_contents(base_path('plugins/Square/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        unset($manifest['name']);
        $plugin = $this->enable($this->placePlugin($manifest), PluginState::InUse, SquareHarness::settings());
        $this->assertNotNull($plugin->recordId);

        return $plugin->recordId;
    }

    /**
     * Run the daily job once, as the scheduler would.
     */
    private function runJob(): void
    {
        $this->app->call([new ReadOutsideSales, 'handle']);
    }

    /**
     * How many rows hold one sale of the plugin.
     *
     * @param  int  $key  The plugin's row key.
     * @param  string  $sale  Square's id for the payment.
     */
    private function salesOf(int $key, string $sale): int
    {
        return DB::table('outside_sales')->where('plugin_id', $key)->where('company_reference', $sale)->count();
    }

    /**
     * The warnings that a sale read again differs from what was written of it.
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function warnings(): array
    {
        return array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && $entry['message'] === 'A sale read again differs from what was written of it, which is kept as it was'));
    }

    /**
     * The time now, as the test has it.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now());
    }
}
