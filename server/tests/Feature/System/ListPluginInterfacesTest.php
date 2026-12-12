<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\Capabilities\PaymentInterface;
use App\Services\Contract\ContractFiles;

/**
 * The operation listPluginInterfaces (docs/design.md INT-19): public and counted as public reading, as the
 * published specification is, it answers the server's plugin interfaces read from the code, so that someone
 * can write a plugin from it: the payment interface with its version, its methods with what each takes and
 * answers, its abilities with the PHP interface each adds, and the objects field by field; the receiver and
 * the rules with what declares them; the manifest's fields, the services a manifest may name and the steps
 * of adding a plugin. It names no installed plugin.
 */
final class ListPluginInterfacesTest extends SystemTestCase
{
    public function test_it_answers_anyone_the_payment_interface_with_its_methods_abilities_and_objects(): void
    {
        $response = $this->callOperation('GET', '/api/v1/pluginInterfaces');

        $response->assertOk();
        $items = array_column($response->json('items'), null, 'id');
        $payment = $items['paymentInterface'];
        $this->assertSame('capability', $payment['role']);
        $this->assertSame('payments', $payment['part']);
        $this->assertSame(PaymentInterface::VERSION, $payment['version']);
        $this->assertSame('server/app/Contracts/Capabilities/PaymentInterface.php', $payment['file']);
        $this->assertSame('Tests\\Support\\Integrations\\FakePaymentPlugin', $payment['fake']);
        $this->assertSame('Tests\\Support\\Integrations\\Conformance\\PaymentInterfaceConformance', $payment['conformance']);
        $this->assertContains('PAY-1', $payment['references']);
        $methods = array_column($payment['methods'], null, 'name');
        $this->assertSame('(PaymentChargeRequest $request): PaymentCharge|Refusal', $methods['chargePaymentMethod']['signature']);
        $this->assertSame(['PaymentChargeRequest'], $methods['chargePaymentMethod']['takes']);
        $this->assertSame(['PaymentCharge', 'Refusal'], $methods['chargePaymentMethod']['answers']);
        $this->assertContains('unavailable', $methods['chargePaymentMethod']['refusals']);
        $this->assertSame('chargesPaymentMethods', $methods['chargePaymentMethod']['ability']);
        $this->assertSame('reportsSettlements', $methods['listSettlements']['ability'], 'An ability\'s own PHP interface adds its methods, each needing the ability.');
        $this->assertArrayNotHasKey('selfTest', $methods, 'What every plugin implements is listed once, as its own.');
        $abilities = array_column($payment['abilities'], null, 'key');
        $this->assertSame('App\\Contracts\\Capabilities\\SettlementReports', $abilities['reportsSettlements']['interface']);
        $this->assertNull($abilities['refundsInPart']['interface']);
        $objects = array_column($response->json('objects'), null, 'name');
        $request = $objects['PaymentChargeRequest'];
        $this->assertSame('request', $request['type']);
        $this->assertSame('App\\Contracts\\Capabilities\\PaymentChargeRequest', $request['className']);
        $fields = array_column($request['fields'], null, 'name');
        $this->assertSame(['type' => 'Money', 'required' => true], self::withoutTags(array_intersect_key($fields['amount'], ['type' => true, 'required' => true])));
        $this->assertFalse($fields['recurring']['required'], 'A field with a default need not be given.');
        $this->assertSame('result', $objects['PaymentCharge']['type']);
        $this->assertArrayHasKey('Money', $objects, 'An object a request holds is followed.');
        $names = array_column($response->json('objects'), 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'The objects are in name order.');
    }

    public function test_it_lists_what_every_plugin_implements_first_and_what_declares_the_receiver_and_the_rules(): void
    {
        $response = $this->callOperation('GET', '/api/v1/pluginInterfaces')->assertOk();

        $items = $response->json('items');
        $this->assertSame(['pluginInterface', 'common'], [$items[0]['id'], $items[0]['role']]);
        $roles = array_column($items, 'role');
        $this->assertSame(['common', 'capability', 'receiver', 'rule', 'declared', 'context'], array_values(array_unique($roles)), 'In the order of the roles.');
        $byId = array_column($items, null, 'id');
        $this->assertSame('the manifest\'s webhook', $byId['webhookReceiver']['declaredBy']);
        $this->assertSame('4', $byId['webhookReceiver']['version']);
        $this->assertSame('the ability addsAccessRule', $byId['accessRule']['declaredBy']);
        $this->assertSame('the ability connectsWithOAuth', $byId['oAuthConnector']['declaredBy']);
        $this->assertSame('a setting of type choice, or a choice map, in the manifest', $byId['settingOptions']['declaredBy']);
        $this->assertSame('2', $byId['accessRule']['version']);
        $this->assertSame('pricing', $byId['priceRule']['part']);
        $this->assertSame('reportsStatus', array_column($items[0]['methods'], 'ability', 'name')['details']);
        $this->assertNotEmpty($response->json('manifestFields'));
        $this->assertContains(['name' => 'name', 'summary' => 'The plugin\'s name, which is its folder\'s.', 'required' => true], self::withoutTags($response->json('manifestFields')));
        $this->assertContains('Psr\\Clock\\ClockInterface', $response->json('allowedServices'));
        $this->assertNotEmpty($response->json('steps'));
    }

    public function test_it_names_no_installed_plugin(): void
    {
        $body = (string) $this->callOperation('GET', '/api/v1/pluginInterfaces')->assertOk()->getContent();

        foreach (scandir(base_path('plugins')) ?: [] as $folder) {
            if (! str_starts_with($folder, '.')) {
                $this->assertStringNotContainsString($folder, $body, 'No installed plugin is named.');
            }
        }
        $this->assertStringNotContainsString('Plugins\\\\', $body);
    }

    public function test_it_is_declared_as_the_published_specification_is(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        /** @var array<string, array<string, array<string, mixed>>> $paths */
        $paths = $contract['paths'];
        $declared = static fn (array $operation): array => array_intersect_key($operation, array_flip(['x-permission', 'x-rateLimitClass', 'x-reauthentication', 'x-scopes', 'security']));

        $this->assertSame($declared($paths['/api/v1/specification']['get']), $declared($paths['/api/v1/pluginInterfaces']['get']));
    }
}
