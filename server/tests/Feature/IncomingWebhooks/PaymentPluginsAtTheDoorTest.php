<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\RateLimits\IpAddress;
use Illuminate\Support\Facades\DB;
use Plugins\AffiniPay\Tests\AffiniPayHarness;
use Plugins\PayPal\Tests\PayPalHarness;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;

/**
 * The payment plugins' calls nobody has proven, through the real door (docs/design.md SEC-26, OPS-13,
 * INT-9, INT-11, R317, R351): what a stranger sends is counted against the address it came from and is
 * never its plugin's fault. AffiniPay reads an event's id and type alone at the door: an event whose
 * record or amount is not of the gateway's forms is stored to be asked back with its id and type alone,
 * counted as it is stored, and one whose id reads as a card's number is stored refused with no body. A
 * PayPal legacy notice is kept whole and read field by field: one carrying PayPal's receipt id is stored
 * to be asked back, and one with a card's number in another field is stored refused with no body.
 */
final class PaymentPluginsAtTheDoorTest extends IncomingWebhooksTestCase
{
    /** The address each call of a test comes from, so its counts are its own. */
    private string $address = '';

    /** How many tests of the run have taken an address. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        // A /64 of each test's own, in a block no other test uses, so no other test's refused calls are
        // counted with its own, and numbered, so its digits never hold the card's that a test looks for.
        $this->address = sprintf('2001:db8:7d:%x::1', self::$addresses++);
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);
    }

    public function test_affinipay_s_misshapen_events_are_kept_as_their_id_and_type_alone_counted_and_never_its_fault(): void
    {
        $plugin = $this->enable('AffiniPay', PluginState::InUse, AffiniPayHarness::settings());
        [$before, $faults] = $this->sofar($plugin);
        $cardLikeRecord = (string) json_encode(['id' => 'evt_cardlike', 'type' => 'transaction.completed', 'data' => ['id' => '4242424242424242', 'type' => 'CHARGE']]);
        $tooLarge = '{"id":"evt_too_large","type":"transaction.completed","data":{"id":"txn_toolarge1","type":"CHARGE","amount":1e999}}';

        $this->sendCall($plugin->id, $cardLikeRecord)->assertStatus(204);
        $this->sendCall($plugin->id, $tooLarge)->assertStatus(204);

        $rows = array_slice($this->rows($plugin), $before);
        $this->assertSame([['waiting', false, true], ['waiting', false, true]], array_map(static fn (\stdClass $row): array => [$row->state, (bool) $row->proven, (bool) $row->counted], $rows), 'Each is stored to be asked back, and counted against its address as it is stored.');
        $this->assertSame(
            [['id' => 'evt_cardlike', 'type' => 'transaction.completed'], ['id' => 'evt_too_large', 'type' => 'transaction.completed']],
            ApiTestCase::withoutTags(array_map(fn (\stdClass $row): mixed => json_decode((string) $this->keptBody($row), true), $rows)),
            'Nothing of a stranger\'s event is kept but its id and type.',
        );
        $this->assertStringNotContainsString('4242424242424242', (string) json_encode($rows));
        $this->assertNoFault($plugin, $faults);
    }

    public function test_an_affinipay_event_whose_id_reads_as_a_card_s_number_is_stored_refused_with_no_body_and_counted(): void
    {
        $plugin = $this->enable('AffiniPay', PluginState::InUse, AffiniPayHarness::settings());
        [$before, $faults] = $this->sofar($plugin);

        $this->sendCall($plugin->id, (string) json_encode(['id' => '4242424242424242', 'type' => 'transaction.completed', 'data' => ['id' => 'txn_cardlike1', 'type' => 'CHARGE']]))
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertRefusedAndCounted($plugin, $before);
        $this->assertNoFault($plugin, $faults);
    }

    public function test_a_paypal_legacy_notice_with_its_receipt_id_is_stored_and_one_with_a_card_s_number_elsewhere_is_refused_and_counted(): void
    {
        $plugin = $this->enable('PayPal', PluginState::InUse, PayPalHarness::settings());
        [$before, $faults] = $this->sofar($plugin);
        $receipt = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receipt_id' => '3012-5109-3782-6103']));
        $card = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receipt_id' => '3012-5109-3782-6103', 'invoice' => '4111 1111 1111 1111']));
        $this->assertTrue(PaymentCardDigits::otherText()->holds($receipt), 'The receipt id reads as a card\'s number when the notice is read whole.');

        $this->sendCall($plugin->id, $receipt, [], 'application/x-www-form-urlencoded')->assertSuccessful();

        $stored = array_slice($this->rows($plugin), $before);
        $this->assertSame([['waiting', false]], array_map(static fn (\stdClass $row): array => [$row->state, (bool) $row->proven], $stored), 'A genuine notice of a payment by card is stored to be asked back.');
        $this->assertSame($receipt, $this->keptBody($stored[0]), 'It is kept whole, so PayPal can confirm it byte for byte.');

        $this->sendCall($plugin->id, $card, [], 'application/x-www-form-urlencoded')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertRefusedAndCounted($plugin, $before + 1);
        $this->assertStringNotContainsString('4111', (string) json_encode($this->keptOfCalls(array_slice($this->rows($plugin), $before))), 'Nothing of the card is kept of either call.');
        $this->assertNoFault($plugin, $faults);
    }

    /**
     * The plugin's last call is stored refused, unproven and with nothing of its body, and one refused
     * credential is counted against the test's address.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $before  How many of its calls were stored before it.
     */
    private function assertRefusedAndCounted(InstalledPlugin $plugin, int $before): void
    {
        $rows = array_slice($this->rows($plugin), $before);
        $this->assertSame([['refused', false, null]], array_map(static fn (\stdClass $row): array => [$row->state, (bool) $row->proven, $row->kept_body], $rows), 'It is stored refused, with nothing of its body.');
        $this->assertSame(1, (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', IpAddress::parse($this->address)?->countedAs())->sum('count'), 'It is counted against the address it came from.');
    }

    /**
     * What the rows keep of the calls themselves: every column, with the kept body as its plain text, and
     * without those the system makes of its own (an id, the digest a record is stored by, a moment), whose
     * digits are random and can hold any four by chance.
     *
     * @param  list<\stdClass>  $rows  The rows, as {@see rows()} reads them.
     * @return list<array<string, mixed>>
     */
    private function keptOfCalls(array $rows): array
    {
        $made = ['id', 'public_id', 'plugin_id', 'record_key', 'received_at', 'processed_at', 'asked_at', 'body_cleared_at'];

        return array_map(fn (\stdClass $row): array => [...array_diff_key((array) $row, array_flip($made)), 'kept_body' => $this->keptBody($row)], $rows);
    }

    /**
     * How many calls the plugin has stored, and how many faults it has, before the test sends its own:
     * the plugins are the installed folders, so other tests' calls and faults may stand.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return array{0: int, 1: int}
     */
    private function sofar(InstalledPlugin $plugin): array
    {
        return [count($this->rows($plugin)), DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count()];
    }

    /**
     * Nothing a stranger sent is recorded as the plugin's fault.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $before  How many faults it had before the test's calls.
     */
    private function assertNoFault(InstalledPlugin $plugin, int $before): void
    {
        $this->assertSame($before, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count(), 'A stranger\'s bytes are no fault of the plugin\'s.');
    }
}
