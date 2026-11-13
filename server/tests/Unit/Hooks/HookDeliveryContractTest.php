<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Services\Contract\ContractComparison;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractDifference;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * The delivery a receiver is sent is declared once (docs/design.md API-1, INT-8): the contract's
 * `webhooks.hookDelivery` and its body's schema are written from the hooks part's declaration, and are
 * what the designed contract has. A contract with no operation of the hooks tag carries no such block.
 */
final class HookDeliveryContractTest extends TestCase
{
    public function test_the_generated_webhooks_block_is_the_designed_one(): void
    {
        $result = $this->compare($this->designed());

        $this->assertSame(1, $result['compared']);
        $this->assertSame([], $result['differences']);
    }

    public function test_a_difference_in_the_delivery_is_found(): void
    {
        $designed = $this->designed();
        $designed['webhooks']['hookDelivery']['post']['parameters'][1]['schema']['pattern'] = '^[0-9a-f]{40}$';
        $designed['components']['schemas']['hookDelivery']['required'] = ['id', 'name'];

        $this->assertSame([
            'deliverHook (WEBHOOK hookDelivery POST)  body.required  designed ["id","name"]  built ["changedFields","facts","happenedAt","id","ids","name","version"]',
            'deliverHook (WEBHOOK hookDelivery POST)  parameters.header:mh-signature.pattern  designed "^[0-9a-f]{40}$"  built "^[0-9a-f]{64}$"',
        ], $this->compare($designed)['differences']);
    }

    public function test_a_contract_with_no_operation_of_its_tag_carries_no_webhook(): void
    {
        $built = $this->app->make(ContractGenerator::class)->generate([], new ContractFrame);

        $this->assertArrayNotHasKey('webhooks', $built);
    }

    /**
     * The designed contract.
     *
     * @return array<string, mixed>
     */
    private function designed(): array
    {
        return ContractFiles::read((new ContractFiles(dirname(base_path())))->contractPath());
    }

    /**
     * Compare the generated delivery with a designed contract.
     *
     * @param  array<string, mixed>  $designed  The designed contract.
     * @return array{compared: int, differences: list<string>}
     */
    private function compare(array $designed): array
    {
        $built = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame)));
        $result = $this->app->make(ContractComparison::class)->compare($designed, $built, operationIds: ['deliverHook']);

        return ['compared' => $result['compared'], 'differences' => array_map(static fn (ContractDifference $difference): string => $difference->line(), $result['differences'])];
    }
}
