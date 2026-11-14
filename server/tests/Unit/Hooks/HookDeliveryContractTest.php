<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\OutgoingWebhook;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Hooks\HookDeliveryWebhook;
use App\Support\Hooks\WebhookSignature;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * The delivery a receiver is sent is declared once (docs/design.md API-1, INT-8): the contract's
 * `webhooks.hookDelivery` and its body's schema are written from the hooks part's declaration, in every
 * contract the code generates, and only one made of some routes on purpose leaves it out.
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

    public function test_every_declared_webhook_is_written_and_only_a_contract_of_some_routes_leaves_one_out(): void
    {
        $generator = $this->app->make(ContractGenerator::class);

        $this->assertArrayHasKey(HookDeliveryWebhook::declaration()->name, $generator->generate([], new ContractFrame)['webhooks'] ?? [], 'A webhook needs no operation of its tag.');
        $this->assertArrayNotHasKey('webhooks', $generator->generate([], new ContractFrame, everyWebhook: false));
    }

    public function test_a_webhook_whose_tag_the_frame_lacks_or_whose_id_is_taken_stops_it(): void
    {
        $declared = HookDeliveryWebhook::declaration();
        $this->app->make(OutgoingWebhooks::class)->declare(new OutgoingWebhook('sampleCall', $declared->operationId, 'sampleTag', 'A call.', 'A sample call.', [], $declared->body, 'Taken.'));

        try {
            $this->app->make(ContractGenerator::class)->generate([], new ContractFrame);
            $this->fail('The webhook was written.');
        } catch (ContractError $error) {
            $this->assertSame([
                "the webhook sampleCall: its tag sampleTag is not one of the contract frame's tags",
                "the webhook sampleCall: the operation id {$declared->operationId} is also the webhook {$declared->name}",
            ], $error->problems);
        }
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
