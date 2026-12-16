<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin's Plugin interfaces page (docs/design.md INT-19, ADM-20): drawn from listPluginInterfaces alone,
 * it shows how a plugin is written, what every plugin implements, the capabilities as a table and a card each,
 * the interfaces beside a capability, the objects a card each, which a signature's typed object leads to, and
 * what the core hands a plugin; it names no installed plugin; and a refused read is drawn in its place.
 */
final class PluginInterfacesTest extends AdminScreenTestCase
{
    private const string PATH = '/api/v1/pluginInterfaces';

    public function test_the_page_draws_each_section_from_the_answer_in_order(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $page = $this->get('/admin/plugin-interfaces');

        self::assertAdminPage($page);
        $page->assertSee('The PHP interfaces a plugin of the server implements, and what each supports: read this to write a plugin.');
        $page->assertSeeInOrder([
            'data-testid="sectionLinks"', 'href="#writingPlugin"', 'href="#interface-paymentInterface"', 'href="#objects"',
            'id="writingPlugin"', 'Read the interface.', '<code>name</code>', 'The plugin&#039;s name.', '<code>Psr\Clock\ClockInterface</code>',
            'id="everyPlugin"', '<code>selfTest</code>',
            'id="capabilities"', 'href="#interface-paymentInterface"', 'Payments', 'Takes payments.',
            'id="interface-paymentInterface"', 'PaymentInterface, version 1', 'Tests\Support\Integrations\FakePaymentPlugin', 'PAY-1',
            '<code>chargePaymentMethod</code>', '<code>chargesPaymentMethods</code>', '<code>invalidArgument, unavailable</code>',
            '<code>reportsSettlements</code>', 'App\Contracts\Capabilities\SettlementReports',
            'id="besideCapability"', 'the manifest&#039;s webhook',
            'id="interface-webhookReceiver"', 'Version 3',
            'id="objects"', 'id="object-PaymentCharge"', 'Result', 'id="object-PaymentChargeRequest"', 'Request', '<code>amount</code>', '<code>Money</code>', 'Yes',
            'id="pluginContext"', 'id="interface-pluginContext"',
        ], false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="noAbilities"'), 'What every plugin implements and the session publisher, which have no abilities here, say so; the payment interface lists its own.');
        $this->assertStringNotContainsString('style=', (string) $page->getContent());
    }

    public function test_a_methods_typed_objects_link_to_their_cards(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $page = $this->get('/admin/plugin-interfaces');

        $page->assertSee('<code>(<a href="#object-PaymentChargeRequest">PaymentChargeRequest</a> $request): <a href="#object-PaymentCharge">PaymentCharge</a>|Refusal</code>', false);
    }

    public function test_the_page_names_no_installed_plugin(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $html = (string) $this->get('/admin/plugin-interfaces')->assertOk()->getContent();

        foreach (['Square', 'PayPal', 'Slack', 'Twilio'] as $plugin) {
            $this->assertStringNotContainsString($plugin, $html);
        }
        $this->assertStringNotContainsString('/admin/plugins/', $html, 'It links to no plugin\'s page.');
    }

    public function test_the_entry_stands_in_alphabetical_order_in_both_developer_menus(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $page = $this->get('/admin/plugin-interfaces');

        self::assertMenuOffers($page, 'Plugin interfaces');
        $page->assertSeeInOrder(['data-testid="adminNavigation"', 'Personal access tokens</span>', 'Plugin interfaces</span>', 'Webhooks</span>'], false);
        $page->assertSeeInOrder(['data-testid="accountDeveloper"', 'API documentation</span>', 'Personal access tokens</span>', 'Plugin interfaces</span>'], false);
    }

    public function test_a_refused_read_is_drawn_in_the_pages_place(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 503, A::refusal('unavailable', 'The plugin interfaces cannot be read right now.'));

        $page = $this->get('/admin/plugin-interfaces');

        $page->assertStatus(503)->assertSee('The plugin interfaces cannot be read right now.')->assertSee('data-testid="refusal"', false);
        $page->assertDontSee('id="writingPlugin"', false);
    }

    /**
     * The answer of listPluginInterfaces the tests script: what every plugin implements, two capabilities, the
     * receiver and one thing the core hands a plugin, and the objects their methods name.
     *
     * @return array<string, mixed>
     */
    private static function answer(): array
    {
        $method = static fn (string $name, string $signature, string $summary, array $takes = [], array $answers = [], array $refusals = [], ?string $ability = null): array => ['name' => $name, 'signature' => $signature, 'summary' => $summary, 'takes' => $takes, 'answers' => $answers, 'refusals' => $refusals, 'ability' => $ability];
        $interface = static fn (string $id, string $name, string $role, ?string $version, string $part, string $summary, array $methods, array $abilities = [], ?string $declaredBy = null, ?string $fake = null, ?string $conformance = null, array $references = []): array => [
            'id' => $id, 'etag' => '"r'.str_pad(dechex(crc32($id)), 32, '0', STR_PAD_LEFT).'"', 'name' => $name, 'className' => 'App\\Contracts\\Capabilities\\'.$name, 'file' => 'server/app/Contracts/Capabilities/'.$name.'.php',
            'role' => $role, 'version' => $version, 'part' => $part, 'summary' => $summary, 'references' => $references, 'methods' => $methods, 'abilities' => $abilities,
            'declaredBy' => $declaredBy, 'fake' => $fake, 'conformance' => $conformance,
        ];
        $field = static fn (string $name, string $type, string $summary, bool $required): array => ['name' => $name, 'type' => $type, 'summary' => $summary, 'required' => $required];
        $object = static fn (string $name, string $type, array $fields): array => ['name' => $name, 'className' => 'App\\Contracts\\Capabilities\\'.$name, 'summary' => 'The '.$name.'.', 'type' => $type, 'fields' => $fields, 'constants' => [], 'constructors' => []];

        return [
            'items' => [
                $interface('pluginInterface', 'PluginInterface', 'common', null, 'integrations', 'What every plugin is.', [$method('selfTest', '(): SelfTestResult|Refusal', 'Run the plugin\'s own test.', [], [], ['addressRefused'])]),
                $interface('paymentInterface', 'PaymentInterface', 'capability', '1', 'payments', "Takes payments. Gives them back.\n\nA second paragraph.", [
                    $method('chargePaymentMethod', '(PaymentChargeRequest $request): PaymentCharge|Refusal', 'Charge a payment method.', ['PaymentChargeRequest'], ['PaymentCharge'], ['invalidArgument', 'unavailable'], 'chargesPaymentMethods'),
                ], [
                    ['key' => 'chargesPaymentMethods', 'etag' => '"r00000000000000000000000000000a01"', 'summary' => 'It charges a saved method.', 'interface' => null],
                    ['key' => 'reportsSettlements', 'etag' => '"r00000000000000000000000000000a02"', 'summary' => 'It reports payouts.', 'interface' => 'App\\Contracts\\Capabilities\\SettlementReports'],
                ], null, 'Tests\\Support\\Integrations\\FakePaymentPlugin', 'Tests\\Support\\Integrations\\Conformance\\PaymentInterfaceConformance', ['section 8.2', 'PAY-1']),
                $interface('sessionPublisherInterface', 'EventPublisherInterface', 'capability', '1', 'events', 'Lists a session elsewhere.', []),
                $interface('webhookReceiver', 'WebhookReceiver', 'receiver', '3', 'integrations', 'Receives calls.', [], [], 'the manifest\'s webhook'),
                $interface('pluginContext', 'PluginContext', 'context', null, 'integrations', 'What the core hands a plugin.', []),
            ],
            'objects' => [
                $object('PaymentCharge', 'result', [$field('referenceId', 'string', 'The charge\'s reference.', true)]),
                $object('PaymentChargeRequest', 'request', [$field('amount', 'Money', 'What to charge.', true)]),
            ],
            'manifestFields' => [['name' => 'name', 'summary' => 'The plugin\'s name.', 'required' => true]],
            'allowedServices' => ['Psr\\Clock\\ClockInterface'],
            'steps' => ['Read the interface.', 'Copy the fake plugin.'],
        ];
    }
}
