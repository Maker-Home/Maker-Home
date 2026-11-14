<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractFrame;
use App\Support\Hooks\HookDeliveryWebhook;
use App\Support\Hooks\WebhookSignature;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * The delivery a receiver is sent is declared once (docs/design.md API-1, INT-8): the contract's
 * `webhooks.hookDelivery` and its body's schema are written from the hooks part's declaration. A contract
 * with no operation of the hooks tag carries no such block.
 */
final class HookDeliveryContractTest extends TestCase
{
    public function test_the_webhooks_block_is_written_from_the_hooks_part_s_declaration(): void
    {
        $declared = HookDeliveryWebhook::declaration();
        $contract = $this->contract();
        $delivery = $contract['webhooks']['hookDelivery']['post'];

        $this->assertSame(['hookDelivery'], array_keys($contract['webhooks']));
        $this->assertSame([$declared->tag], $delivery['tags']);
        $this->assertSame($declared->operationId, $delivery['operationId']);
        $this->assertSame($declared->summary, $delivery['summary']);
        $this->assertSame($declared->description, $delivery['description']);
        $this->assertSame([WebhookSignature::TIMESTAMP_HEADER, WebhookSignature::SIGNATURE_HEADER], array_column($delivery['parameters'], 'name'));
        $this->assertSame(['header'], array_values(array_unique(array_column($delivery['parameters'], 'in'))));
        $this->assertSame('^[0-9a-f]{64}$', $delivery['parameters'][1]['schema']['pattern']);
        $this->assertSame(['$ref' => '#/components/schemas/hookDelivery'], $delivery['requestBody']['content']['application/json']['schema']);
        $this->assertSame(['2XX' => ['description' => $declared->answered]], $delivery['responses']);
    }

    public function test_the_delivery_body_is_the_schema_of_its_resource_class(): void
    {
        $body = $this->contract()['components']['schemas']['hookDelivery'];

        $this->assertSame(['id', 'name', 'version', 'happenedAt', 'ids', 'changedFields', 'facts'], array_keys($body['properties']));
        $this->assertSame($body['required'], array_keys($body['properties']), 'Every field of the delivery is always there.');
        $this->assertFalse($body['additionalProperties']);
    }

    public function test_a_contract_with_no_operation_of_its_tag_carries_no_webhook(): void
    {
        $built = $this->app->make(ContractGenerator::class)->generate([], new ContractFrame);

        $this->assertArrayNotHasKey('webhooks', $built);
    }

    /**
     * The contract the code generates.
     *
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        return ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame)));
    }
}
