<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PaymentProvider;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Support\Integrations\ManifestRefused;
use App\Support\Integrations\ProviderManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\FakePaymentProvider;
use Tests\Support\Integrations\TestProviderFolders;

/**
 * A payment provider's manifest says how its checkout is shown (docs/design.md section 8.2, PAY-2,
 * SEC-18): what it presents, its own script for fields, and the hosts a checkout page must allow by
 * directive, or, for one that sends the payer away, the hosts it sends them to. Each is read whole and
 * refused when it is not of its shape, and no other capability names any of them.
 */
final class PaymentManifestTest extends TestCase
{
    /** What a provider that sends the payer away changes of the well-formed manifest. */
    private const array REDIRECT = ['presents' => 'redirect', 'checkoutScript' => null, 'scriptHosts' => null, 'frameHosts' => null, 'connectHosts' => null, 'redirectHosts' => ['pay.example', '*.checkout.pay.example']];

    public function test_a_payment_provider_s_checkout_fields_are_read_whole(): void
    {
        $manifest = ProviderManifest::read($this->json([]), 'Pay');

        $this->assertSame(PaymentPresentationKind::Fields, $manifest->presents);
        $this->assertSame('checkout.js', $manifest->checkoutScript);
        $this->assertSame(['js.pay.example'], $manifest->checkoutHosts->scriptHosts);
        $this->assertSame(['*.frames.pay.example'], $manifest->checkoutHosts->frameHosts);
        $this->assertSame(['api.pay.example'], $manifest->checkoutHosts->connectHosts);
        $this->assertSame([], $manifest->checkoutHosts->imageHosts);
        $this->assertSame([PaymentProviderAbility::ChargesSavedMethod, PaymentProviderAbility::RefundsInPart], $manifest->abilities);
    }

    public function test_a_provider_that_sends_the_payer_away_names_no_script_and_no_page_host_and_names_where_it_sends_them(): void
    {
        $manifest = ProviderManifest::read($this->json(self::REDIRECT), 'Pay');

        $this->assertSame([PaymentPresentationKind::Redirect, null, [], ['pay.example', '*.checkout.pay.example']], [$manifest->presents, $manifest->checkoutScript, $manifest->checkoutHosts->scriptHosts, $manifest->redirectHosts]);
    }

    public function test_another_capability_names_none_of_them(): void
    {
        $manifest = ProviderManifest::read((string) json_encode(TestProviderFolders::scriptedManifest('Mail')), 'Mail');

        $this->assertNull($manifest->presents);
        $this->assertNull($manifest->checkoutScript);
        $this->expectException(ManifestRefused::class);
        ProviderManifest::read((string) json_encode([...TestProviderFolders::scriptedManifest('Mail'), 'presents' => 'fields']), 'Mail');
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

        ProviderManifest::read($this->json($changes), 'Pay');
    }

    /**
     * A payment provider's manifest, with what a test changes; a null leaves a field out.
     *
     * @param  array<string, mixed>  $changes  The changes.
     */
    private function json(array $changes): string
    {
        $manifest = [
            ...TestProviderFolders::scriptedManifest('Pay'),
            'capability' => 'paymentProvider',
            'contractVersion' => PaymentProvider::VERSION,
            'class' => FakePaymentProvider::class,
            'abilities' => ['chargesSavedMethod', 'refundsInPart'],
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
