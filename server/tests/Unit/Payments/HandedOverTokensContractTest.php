<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * The tokens a hand-over of saved methods takes are secrets in the contract (docs/design.md LOG-3, R269,
 * PAY-48): both tokens of each pair carry the mark `x-secret`, so a client keeps them out of its traces,
 * on an operation that is not first-party only. The committed contract is read, which another test holds
 * to what the code generates.
 */
final class HandedOverTokensContractTest extends TestCase
{
    public function test_both_tokens_of_a_handed_over_pair_are_marked_secret_on_an_operation_any_client_may_call(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $operation = $contract['paths']['/api/v1/paymentPlugins/{pluginId}/recordHandedOverMethods']['post'] ?? null;
        $this->assertIsArray($operation);
        $this->assertArrayNotHasKey('x-firstParty', $operation, 'An admin records a hand-over from any client.');
        $schema = $contract['components']['schemas']['recordHandedOverMethodsRequest'] ?? null;
        $this->assertIsArray($schema);
        $pair = $schema['properties']['pairs']['additionalProperties']['properties'] ?? null;
        $this->assertIsArray($pair);

        $this->assertTrue($pair['oldToken']['x-secret'] ?? false, 'The old token is a secret.');
        $this->assertTrue($pair['newToken']['x-secret'] ?? false, 'The new token is a secret.');
        $this->assertArrayNotHasKey('x-secret', $schema['properties']['pairs'], 'The mark stands on each token, where the rules declare it.');
    }
}
