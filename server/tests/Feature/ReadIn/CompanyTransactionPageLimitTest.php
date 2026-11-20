<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Enums\Integrations\PaymentTransactionType;
use App\Enums\Integrations\PluginState;
use App\Enums\ReadIn\ReadInType;
use App\Jobs\ReadIn\ReadCompanyTransactions;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\ReadIn\CompanyTransactionReading;
use App\Services\ReadIn\CompanyTransactions;
use App\Services\ReadIn\ReadInMarks;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Plugins\AffiniPay\GatewayApi;
use Plugins\AffiniPay\Tests\AffiniPayHarness;
use Plugins\AffiniPay\Tests\RecordedGateway;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Feature\Integrations\IntegrationsTestCase;

/**
 * A page of the gateway's transactions read as the core reads it, through the guard (docs/design.md
 * PAY-14, INT-11): a full page that holds a charge taken and then voided, which is two transactions, is no
 * fault of the plugin, both are written, and the mark moves. The gateway is recorded, and nothing leaves
 * the process.
 */
final class CompanyTransactionPageLimitTest extends IntegrationsTestCase
{
    private RecordedGateway $gateway;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->gateway = new RecordedGateway($this->app->make(ClockInterface::class));
        // The plugin's own HTTP client would reach the gateway; it is given the recorded one instead.
        $this->app->instance(GatewayApi::class, new GatewayApi($this->gateway->http, $this->app->make(LoggerInterface::class)));
    }

    public function test_a_full_page_with_a_voided_charge_is_read_through_the_guard_both_are_written_and_the_mark_moves(): void
    {
        $plugin = $this->enable('AffiniPay', PluginState::InUse, AffiniPayHarness::settings());
        $this->assertNotNull($plugin->recordId);
        $key = $plugin->recordId;
        $now = \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now());
        $from = $now->modify('-30 days');
        $marks = $this->app->make(ReadInMarks::class);
        // Read from long before any payment another test of the run left on the ledger, so none starts it again.
        $marks->moveTo($key, ReadInType::Transactions, $from, new \DateTimeImmutable('@0'));
        $voided = $this->keep('VOIDED', $from->modify('+1 hour'), ['modified' => self::moment($from->modify('+2 hours'))]);
        for ($index = 1; $index < CompanyTransactionReading::PAGE_LIMIT; $index++) {
            $this->keep('COMPLETED', $from->modify('+2 hours +'.$index.' seconds'));
        }
        $transactions = $this->app->make(CompanyTransactions::class);
        $before = $transactions->countOf($key);
        $faults = DB::table('plugin_faults')->where('plugin_id', $key)->count();
        Carbon::setTestNow(Carbon::instance($from->modify('+15 days')));

        $this->app->call([new ReadCompanyTransactions, 'handle']);

        $this->assertSame($faults, DB::table('plugin_faults')->where('plugin_id', $key)->count(), 'A full page with a voided charge on it is no fault.');
        $this->assertSame($before + CompanyTransactionReading::PAGE_LIMIT + 1, $transactions->countOf($key), 'Every charge, and the void as a refund, is written.');
        $this->assertSame(PaymentTransactionType::Charge, $transactions->find($key, (string) $voided['id'])?->type);
        $this->assertSame((string) $voided['id'], $transactions->find($key, $voided['id'].':voided')?->charge_company_reference);
        $searches = array_filter($this->gateway->requests(), static fn (Request $request): bool => str_ends_with((string) strtok($request->url(), '?'), '/v1/transactions'));
        $this->assertCount(2, $searches, 'The recorded gateway was asked, two pages of fifty.');
        $this->assertSame($from->modify('+'.CompanyTransactionReading::PERIOD_SECONDS.' seconds')->getTimestamp(), $marks->readUntil($key, ReadInType::Transactions)?->getTimestamp(), 'The week is read whole; the next has not settled.');
    }

    /**
     * Keep a charge at the gateway, taken, made at a moment.
     *
     * @param  string  $status  Its status.
     * @param  \DateTimeImmutable  $created  When it was made.
     * @param  array<string, mixed>  $more  Its other fields.
     * @return array<string, mixed>
     */
    private function keep(string $status, \DateTimeImmutable $created, array $more = []): array
    {
        return $this->gateway->keep([
            'type' => 'CHARGE',
            'status' => $status,
            'amount' => 1_000,
            'amount_refunded' => 0,
            'currency' => 'USD',
            'auto_capture' => true,
            'account_id' => RecordedGateway::ACCOUNT_ID,
            'created' => self::moment($created),
            'modified' => self::moment($created),
            ...$more,
        ]);
    }

    /**
     * A moment as the gateway writes one.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
