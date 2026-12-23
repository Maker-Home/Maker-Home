<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Http\Controllers\Api\Links\ExchangeSinglePurposeLink;
use App\Http\Controllers\Api\MailingLists\UnsubscribeOneClick;
use App\Http\Controllers\Api\Registrations\SignSignatureRequestAgreement;
use App\Services\Contract\ContractFiles;
use App\Support\Api\OperationDeclarations;
use Tests\TestCase;

/**
 * A single-purpose link's secret and a mail application's one-click unsubscribe secret are secret inputs in the
 * committed contract (LOG-3, API-1, SEC-32).
 */
final class LinkSecretContractTest extends TestCase
{
    public function test_the_secret_of_an_exchange_is_marked_secret_on_a_public_operation_any_client_may_call(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $operation = $contract['paths']['/api/v1/linkSessions']['post'] ?? null;
        $this->assertIsArray($operation);
        $this->assertArrayNotHasKey('x-firstParty', $operation, 'Whoever holds the link calls it from any client.');
        $schema = $contract['components']['schemas']['exchangeSinglePurposeLinkRequest'] ?? null;
        $this->assertIsArray($schema);

        $this->assertTrue($schema['properties']['secret']['x-secret'] ?? false, 'The secret is a secret.');
        $this->assertSame([ExchangeSinglePurposeLink::class, UnsubscribeOneClick::class, SignSignatureRequestAgreement::class], OperationDeclarations::PUBLIC_LINK_SECRETS);
    }

    public function test_the_secret_of_a_one_click_unsubscribe_is_marked_secret_on_a_public_operation_any_client_may_call(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $operation = $contract['paths']['/api/v1/addressSubscriptions/unsubscribe']['post'] ?? null;
        $this->assertIsArray($operation);
        $this->assertArrayNotHasKey('x-firstParty', $operation, 'A mail application calls it.');
        $secret = array_values(array_filter((array) ($operation['parameters'] ?? []), static fn (mixed $parameter): bool => is_array($parameter) && ($parameter['name'] ?? null) === 'secret'));
        $this->assertCount(1, $secret);

        $this->assertTrue($secret[0]['schema']['x-secret'] ?? false, 'The secret is a secret.');
    }
}
