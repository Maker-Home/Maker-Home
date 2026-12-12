<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Payments\Charge;
use App\Services\Ledger\Ledger;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\MethodWorker;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\PaymentCardDigits;
use Database\Fixtures\PaymentsFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * Nothing of a card and no token goes where it must not (docs/design.md PAY-1, PAY-3, LOG-3, AUD-9): a
 * method is saved, charged, charged again by a company that answers with a card's number in its words,
 * and removed, and then every place a value can land is read: no token is in a log line, an audit entry,
 * a kept-apart value, a job's payload or a hook; no number shaped like a card is in any of those or in
 * the part's own rows; and the token's own column holds it encrypted, never as it was given. The tokens of
 * a hand-over, sent as an operation's input, reach none of those places, nor a security event, a kept
 * answer or an answer, whether the call is taken or refused (LOG-3, R269).
 */
final class NoCardDataTest extends PaymentsTestCase
{
    /** The card number the fake company's words carry when it is told to answer wrongly. */
    private const string CARD = '4111111111111111';

    private MemoryLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->logger);
        foreach ([PaymentMethods::class, Charger::class, ChargeWorker::class, MethodWorker::class, Ledger::class] as $logs) {
            $this->app->forgetInstance($logs);
        }
        $this->payments = $this->app->make(PaymentsFixture::class);
    }

    public function test_no_token_and_no_card_number_reaches_a_log_line_an_audit_entry_a_job_or_a_hook(): void
    {
        $before = [];
        foreach (['audit_entries', 'audit_sensitive_values', 'hook_outbox', 'plugin_faults'] as $table) {
            $before[$table] = (int) DB::table($table)->max('id');
        }
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $saved = $this->fakeMethod();
        $method = $this->payments->savedMethod($payer, $plugin, $saved);
        $paid = $this->payments->charge($this->ledgerRows->invoice($payer, [2500]));
        $payloads = $this->payloads();
        $this->work();
        $this->provider->answersWrong['chargePaymentMethod'] = 'refusal';
        $refused = $this->payments->charge($this->ledgerRows->invoice($payer, [900]));
        $payloads = [...$payloads, ...$this->payloads()];
        $this->work();
        $this->app->make(PaymentMethods::class)->remove($method);
        $payloads = [...$payloads, ...$this->payloads()];
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($paid->id)->sole()->state);
        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->whereKey($refused->id)->sole()->state);
        $this->assertNotSame([], $this->logger->entries());
        $places = [
            'log lines' => array_map(static fn (array $entry): string => $entry['message'].' '.json_encode($entry['context'], JSON_THROW_ON_ERROR), $this->logger->entries()),
            'audit entries' => $this->since('audit_entries', $before['audit_entries'], 'changes'),
            'kept-apart values' => $this->since('audit_sensitive_values', $before['audit_sensitive_values']),
            'job payloads' => $payloads,
            'hooks' => $this->since('hook_outbox', $before['hook_outbox']),
            'faults' => $this->since('plugin_faults', $before['plugin_faults']),
        ];
        foreach ($places as $place => $texts) {
            foreach ($texts as $text) {
                $this->assertStringNotContainsString($saved->token, $text, "The token is in the {$place}.");
                $this->assertStringNotContainsString(self::CARD, $text, "A card's number is in the {$place}.");
                $this->assertFalse(PaymentCardDigits::otherText()->holds($text), "Something shaped like a card's number is in the {$place}: {$text}");
            }
        }
        foreach (['payment_methods', 'charges', 'charge_lines', 'method_removals'] as $table) {
            foreach ($this->rows($table, $payer->id) as $row) {
                $this->assertStringNotContainsString($saved->token, $row, "The token is in {$table} as it was given.");
                $this->assertFalse(PaymentCardDigits::otherText()->holds($row), "Something shaped like a card's number is in {$table}.");
            }
        }
        $this->assertSame($saved->token, $this->app->make(PaymentMethods::class)->tokenOf($method), 'The token is kept, encrypted.');
    }

    public function test_the_tokens_of_a_hand_over_reach_no_log_line_audit_entry_job_kept_answer_security_event_or_answer(): void
    {
        $before = [];
        foreach (['audit_entries', 'audit_sensitive_values', 'hook_outbox', 'plugin_faults', 'security_events', 'idempotency_keys'] as $table) {
            $before[$table] = (int) DB::table($table)->max('id');
        }
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->payments->savedMethod($person, $old, $this->fakeMethod());
        $oldToken = $this->app->make(PaymentMethods::class)->tokenOf($method);
        $newToken = 'fake-pm-succeeded-handed'.bin2hex(random_bytes(4));
        $this->provider->handedOver[$newToken] = new SavedPaymentMethod($newToken, PaymentMethodType::Card, 'Other', $method->last_four, $method->expiry_month, $method->expiry_year);
        $strangers = ['fake-pm-nobody-'.bin2hex(random_bytes(4)), 'fake-pm-nobody-'.bin2hex(random_bytes(4))];
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchRecordHandedOverMethods, Permission::MoneyBillerSwitchSwitchBiller]);
        $responses = [];

        $responses[] = $this->callOperationFromRead('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/recordHandedOverMethods', ['pairs' => [['oldToken' => $oldToken, 'newToken' => $newToken], ['oldToken' => $strangers[0], 'newToken' => $strangers[1]]]], $as)
            ->assertStatus(202)->assertJsonPath('ordered', 1);
        $responses[] = $this->callOperationFromRead('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/recordHandedOverMethods', ['pairs' => [['oldToken' => $oldToken, 'newToken' => $newToken, 'note' => 'x']]], $as)->assertStatus(400);
        $responses[] = $this->callOperationFromRead('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/recordHandedOverMethods', ['pairs' => [['oldToken' => $oldToken, 'newToken' => $newToken.str_repeat('x', SavedPaymentMethod::TOKEN_MAX_LENGTH)]]], $as)->assertStatus(400);
        $payloads = $this->payloads();
        $this->work();

        $this->assertSame($receiving->recordId, $this->app->make(PaymentMethods::class)->savedFor($person)?->plugin_id, 'The hand-over was carried out.');
        $places = [
            'log lines' => array_map(static fn (array $entry): string => $entry['message'].' '.json_encode($entry['context'], JSON_THROW_ON_ERROR), $this->logger->entries()),
            'audit entries' => $this->since('audit_entries', $before['audit_entries'], 'changes'),
            'kept-apart values' => $this->since('audit_sensitive_values', $before['audit_sensitive_values']),
            'job payloads' => $payloads,
            'hooks' => $this->since('hook_outbox', $before['hook_outbox']),
            'faults' => $this->since('plugin_faults', $before['plugin_faults']),
            'security events' => $this->since('security_events', $before['security_events']),
            'kept answers' => $this->since('idempotency_keys', $before['idempotency_keys']),
            'answers' => array_map(static fn (TestResponse $response): string => (string) $response->getContent(), $responses),
            'saved methods' => array_values(array_map(static fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR), DB::table('payment_methods')->where('person_id', $person->id)->get()->all())),
        ];
        $this->assertNotSame([], $places['log lines']);
        foreach ($places as $place => $texts) {
            foreach ($texts as $text) {
                foreach ([$oldToken, $newToken, ...$strangers] as $token) {
                    $this->assertStringNotContainsString($token, $text, "A handed-over token is in the {$place}.");
                }
            }
        }
    }

    /**
     * The rows a table was given since a row key, each as its JSON, or one column of each: an audit
     * entry's changes, since its fingerprints are random hex in which a run of digits can stand by chance.
     *
     * @param  string  $table  The table.
     * @param  int  $after  The last row key before the test.
     * @param  ?string  $column  The one column to read; every column when null.
     * @return list<string>
     */
    private function since(string $table, int $after, ?string $column = null): array
    {
        $rows = DB::table($table)->where('id', '>', $after)->orderBy('id')->get()->all();

        return array_values(array_map(static fn (object $row): string => $column === null ? json_encode($row, JSON_THROW_ON_ERROR) : (string) json_encode(((array) $row)[$column] ?? null, JSON_THROW_ON_ERROR), $rows));
    }

    /**
     * Every row of a table, each as its JSON.
     *
     * @param  string  $table  The table.
     * @param  int  $payerKey  The payer's row key, whose rows alone are read where the table names a person.
     * @return list<string>
     */
    private function rows(string $table, int $payerKey): array
    {
        $query = DB::table($table);
        if (in_array($table, ['payment_methods', 'charges'], true)) {
            $query->where('person_id', $payerKey);
        }

        return array_values(array_map(static fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR), $query->get()->all()));
    }

    /**
     * The payloads of the jobs waiting on the test's queue, as they are stored.
     *
     * @return list<string>
     */
    private function payloads(): array
    {
        return array_values(array_map(static fn (mixed $payload): string => (string) $payload, DB::table('jobs')->where('queue', $this->queue)->pluck('payload')->all()));
    }
}
