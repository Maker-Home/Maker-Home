<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin's Plugin interfaces pages (docs/design.md INT-19, ADM-20), drawn from listPluginInterfaces alone:
 * the index shows how a plugin is written and lists every interface by its group, each leading to its own
 * page; the page of an interface draws it alone, with a card each of the objects its methods name and those
 * they hold, which a signature's typed object leads to, and an id the server does not have is not found;
 * neither names an installed plugin; and a refused read is drawn in the page's place.
 */
final class PluginInterfacesTest extends AdminScreenTestCase
{
    private const string PATH = '/api/v1/pluginInterfaces';

    public function test_the_index_draws_each_section_and_leads_each_interface_to_its_page(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $page = $this->get('/admin/plugin-interfaces');

        self::assertAdminPage($page);
        $page->assertSee('The PHP interfaces a plugin of the server implements, and what each supports: read this to write a plugin.');
        $page->assertSeeInOrder([
            'data-testid="sectionLinks"', 'href="#writingPlugin"', 'href="#capabilities"', 'href="#pluginContext"',
            'id="writingPlugin"', 'Read the interface.', '<code>name</code>', 'The plugin&#039;s name.', '<code>Psr\Clock\ClockInterface</code>',
            'id="everyPlugin"', 'href="http://localhost/admin/plugin-interfaces/pluginInterface"><code>PluginInterface</code>', 'Integrations', 'What every plugin is.',
            'id="capabilities"', 'href="http://localhost/admin/plugin-interfaces/paymentInterface"><code>paymentInterface</code>', 'Payments', '<td data-label="Version">1</td>', 'Takes payments.',
            'href="http://localhost/admin/plugin-interfaces/sessionPublisherInterface"><code>sessionPublisherInterface</code>',
            'id="besideCapability"', 'href="http://localhost/admin/plugin-interfaces/webhookReceiver"><code>WebhookReceiver</code>', 'the manifest&#039;s webhook', '<td data-label="Version">3</td>',
            'id="pluginContext"', 'href="http://localhost/admin/plugin-interfaces/pluginContext"><code>PluginContext</code>',
        ], false);
        $this->assertSame(5, substr_count((string) $page->getContent(), 'data-testid="interfaceRow"'));
        $page->assertDontSee('Gives them back.');
        $page->assertDontSee('<code>chargePaymentMethod</code>', false);
        $page->assertDontSee('id="object-', false);
        $this->assertStringNotContainsString('style=', (string) $page->getContent());
    }

    public function test_the_page_of_an_interface_draws_it_alone_with_the_objects_it_names_and_those_they_hold(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $page = $this->get('/admin/plugin-interfaces/paymentInterface');

        self::assertAdminPage($page);
        $page->assertSeeInOrder([
            'href="http://localhost/admin/plugin-interfaces"', 'Plugin interfaces', '<h1 class="page-title">paymentInterface</h1>', 'PaymentInterface, version 1',
            'id="interface-paymentInterface"', 'Tests\Support\Integrations\FakePaymentPlugin', 'PAY-1', 'Takes payments. Gives them back.', 'A second paragraph.',
            '<code>chargePaymentMethod</code>', '<code>chargesPaymentMethods</code>', '<code>invalidArgument, unavailable</code>',
            '<code>reportsSettlements</code>', 'App\Contracts\Capabilities\SettlementReports',
            'id="objects"', 'id="object-PaymentCharge"', 'Result', 'id="object-PaymentChargeRequest"', 'Request', '<code>amount</code>', '<code>Money</code>', 'Yes',
            'id="object-Money"', 'Value',
        ], false);
        $page->assertSee('<code>(<a href="#object-PaymentChargeRequest">PaymentChargeRequest</a> $request): <a href="#object-PaymentCharge">PaymentCharge</a>|Refusal</code>', false);
        $page->assertDontSee('id="object-Unnamed"', false);
        $page->assertDontSee('<code>selfTest</code>', false);
        $page->assertDontSee('id="writingPlugin"', false);
        $this->assertStringNotContainsString('style=', (string) $page->getContent());
    }

    public function test_the_page_of_an_interface_that_is_no_capability_is_headed_by_its_class_and_version(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $page = $this->get('/admin/plugin-interfaces/webhookReceiver');

        $page->assertOk()->assertSeeInOrder(['<h1 class="page-title">WebhookReceiver</h1>', 'Version 3', 'Receives calls.'], false);
        $page->assertDontSee('id="objects"', false);
    }

    public function test_an_interface_the_server_does_not_have_is_not_found(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $this->get('/admin/plugin-interfaces/noSuchInterface')->assertNotFound();
    }

    public function test_the_page_names_no_installed_plugin(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', self::PATH, 200, self::answer());
        $this->api->respond('GET', self::PATH, 200, self::answer());

        $html = (string) $this->get('/admin/plugin-interfaces')->assertOk()->getContent();

        $html .= (string) $this->get('/admin/plugin-interfaces/paymentInterface')->assertOk()->getContent();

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
     * receiver and one thing the core hands a plugin, the objects their methods name, one those hold and one
     * nothing names.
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
                $object('Money', 'value', [$field('cents', 'int', 'The amount in cents.', true)]),
                $object('Unnamed', 'value', []),
            ],
            'manifestFields' => [['name' => 'name', 'summary' => 'The plugin\'s name.', 'required' => true]],
            'allowedServices' => ['Psr\\Clock\\ClockInterface'],
            'steps' => ['Read the interface.', 'Copy the fake plugin.'],
        ];
    }
}
