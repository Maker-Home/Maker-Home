<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PaymentInterface;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Integrations\ManifestRefused;
use App\Support\Integrations\PluginManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * A payment plugin's manifest says how its checkout is shown (`docs/requirements/payments.md`, PAY-2,
 * SEC-18): what it presents, its own script for fields, and the hosts a checkout page must allow by
 * directive, or, for one that sends the payer away, the hosts it sends them to. Each is read whole and
 * refused when it is not of its shape, and no other capability names any of them. One that reports the
 * subscriptions its company runs itself says how a payer cancels one there, by an https address and
 * steps in words, and no other plugin says it (PAY-59, P3).
 */
final class PaymentManifestTest extends TestCase
{
    /** What a plugin that sends the payer away changes of the well-formed manifest. */
    private const array REDIRECT = ['presents' => 'redirect', 'checkoutScript' => null, 'scriptHosts' => null, 'frameHosts' => null, 'connectHosts' => null, 'redirectHosts' => ['pay.example', '*.checkout.pay.example']];

    public function test_a_payment_plugin_s_checkout_fields_are_read_whole(): void
    {
        $manifest = PluginManifest::read($this->json([]), 'Pay');

        $this->assertSame(PaymentPresentationType::Fields, $manifest->presents);
        $this->assertSame('checkout.js', $manifest->checkoutScript);
        $this->assertSame(['js.pay.example'], $manifest->checkoutHosts->scriptHosts);
        $this->assertSame(['*.frames.pay.example'], $manifest->checkoutHosts->frameHosts);
        $this->assertSame(['api.pay.example'], $manifest->checkoutHosts->connectHosts);
        $this->assertSame([], $manifest->checkoutHosts->imageHosts);
        $this->assertSame([PaymentAbility::ChargesPaymentMethods, PaymentAbility::RefundsInPart], $manifest->abilities);
    }

    public function test_a_plugin_that_sends_the_payer_away_names_no_script_and_no_page_host_and_names_where_it_sends_them(): void
    {
        $manifest = PluginManifest::read($this->json(self::REDIRECT), 'Pay');

        $this->assertSame([PaymentPresentationType::Redirect, null, [], ['pay.example', '*.checkout.pay.example']], [$manifest->presents, $manifest->checkoutScript, $manifest->checkoutHosts->scriptHosts, $manifest->redirectHosts]);
    }

    public function test_a_plugin_that_reports_subscriptions_says_how_a_payer_cancels_one_and_another_says_nothing(): void
    {
        $reports = ['abilities' => ['reportsSubscriptions'], 'cancelUrl' => 'https://pay.example/help/cancel', 'cancelInstructions' => 'Open the automatic payments and cancel it.'];
        $manifest = PluginManifest::read($this->json($reports), 'Pay');
        $plain = PluginManifest::read($this->json([]), 'Pay');

        $this->assertSame(['https://pay.example/help/cancel', 'Open the automatic payments and cancel it.'], [$manifest->cancelUrl, $manifest->cancelInstructions]);
        $this->assertSame([null, null], [$plain->cancelUrl, $plain->cancelInstructions]);
    }

    public function test_another_capability_names_none_of_them(): void
    {
        $manifest = PluginManifest::read((string) json_encode(TestPluginFolders::scriptedManifest('Mail')), 'Mail');

        $this->assertNull($manifest->presents);
        $this->assertNull($manifest->checkoutScript);
        $this->expectException(ManifestRefused::class);
        PluginManifest::read((string) json_encode([...TestPluginFolders::scriptedManifest('Mail'), 'presents' => 'fields']), 'Mail');
    }

    /**
     * Payment manifests that are refused, with what is wrong.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refused(): array
    {
        return [
            'no way of presenting' => [['presents' => null], 'does not say how its checkout is shown'],
            'a way there is not' => [['presents' => 'popup'], 'does not say how its checkout is shown'],
            'fields with no script' => [['checkoutScript' => null], 'names its own checkout script'],
            'a script outside its folder' => [['checkoutScript' => '../shared/checkout.js'], 'names its own checkout script'],
            'a script that is not one' => [['checkoutScript' => 'checkout.php'], 'names its own checkout script'],
            'a host with a scheme' => [['scriptHosts' => ['https://js.pay.example']], 'not a host\'s name'],
            'a host with a port' => [['connectHosts' => ['api.pay.example:8443']], 'not a host\'s name'],
            'a wildcard past the first label' => [['frameHosts' => ['frames.*.pay.example']], 'not a host\'s name'],
            'hosts as text' => [['imageHosts' => 'img.pay.example'], 'list of host names'],
            'a script with a line feed after it' => [['checkoutScript' => "checkout.js\n"], 'names its own checkout script'],
            'a redirect with a script' => [[...self::REDIRECT, 'checkoutScript' => 'checkout.js'], 'no checkout script and no host'],
            'a redirect with hosts' => [[...self::REDIRECT, 'scriptHosts' => ['js.pay.example']], 'no checkout script and no host'],
            'a redirect that names no host it sends to' => [[...self::REDIRECT, 'redirectHosts' => null], 'names the hosts it sends them to'],
            'a redirect host that is an address' => [[...self::REDIRECT, 'redirectHosts' => ['https://pay.example']], 'redirect host that is not a host\'s name'],
            'fields that name a redirect host' => [['redirectHosts' => ['pay.example']], 'names no redirect host'],
            'subscriptions with no cancel address' => [['abilities' => ['reportsSubscriptions'], 'cancelInstructions' => 'Cancel it.'], 'gives no https address'],
            'subscriptions with a plain address' => [['abilities' => ['reportsSubscriptions'], 'cancelUrl' => 'http://pay.example/cancel', 'cancelInstructions' => 'Cancel it.'], 'gives no https address'],
            'subscriptions with no steps' => [['abilities' => ['reportsSubscriptions'], 'cancelUrl' => 'https://pay.example/cancel'], 'has no cancelInstructions'],
            'cancel steps with no subscriptions' => [['cancelUrl' => 'https://pay.example/cancel', 'cancelInstructions' => 'Cancel it.'], 'reports no subscriptions'],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes  What differs from a well-formed payment manifest.
     * @param  string  $why  What the refusal says.
     */
    #[DataProvider('refused')]
    public function test_a_payment_manifest_that_is_not_well_formed_is_refused_with_what_is_wrong(array $changes, string $why): void
    {
        $this->expectException(ManifestRefused::class);
        $this->expectExceptionMessage($why);

        PluginManifest::read($this->json($changes), 'Pay');
    }

    /**
     * A payment plugin's manifest, with what a test changes; a null leaves a field out.
     *
     * @param  array<string, mixed>  $changes  The changes.
     */
    private function json(array $changes): string
    {
        $manifest = [
            ...TestPluginFolders::scriptedManifest('Pay'),
            'capability' => 'paymentInterface',
            'contractVersion' => PaymentInterface::VERSION,
            'class' => FakePaymentPlugin::class,
            'abilities' => ['chargesPaymentMethods', 'refundsInPart'],
            'services' => [ClockInterface::class],
            'presents' => 'fields',
            'checkoutScript' => 'checkout.js',
            'scriptHosts' => ['js.pay.example'],
            'frameHosts' => ['*.frames.pay.example'],
            'connectHosts' => ['api.pay.example'],
            ...$changes,
        ];

        return (string) json_encode(array_filter($manifest, static fn (mixed $value): bool => $value !== null));
    }
}
