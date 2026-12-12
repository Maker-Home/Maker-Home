<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * The access check as the contract and the generated client carry it (docs/design.md ACC-8, LOG-3,
 * ACC-14, R269): the scanned credential is marked a secret, on an operation any key may call, and the
 * client takes it as a sensitive parameter, left out where a person is asked about; the answer is the six fields, each always there. The committed
 * files are read, which other tests hold to what the code generates.
 */
final class AccessCheckContractTest extends TestCase
{
    public function test_the_credential_is_a_secret_in_the_contract_and_a_sensitive_parameter_of_the_client(): void
    {
        $root = dirname(__DIR__, 4);
        $contract = ContractFiles::read($root.'/api/openapi.json');
        $operation = $contract['paths']['/api/v1/access/check']['post'] ?? null;
        $this->assertIsArray($operation);
        $this->assertSame('checkAccess', $operation['operationId']);
        $this->assertArrayNotHasKey('x-firstParty', $operation, 'Any key that holds the permission calls it.');
        $request = $contract['components']['schemas']['checkAccessRequest'] ?? null;
        $this->assertIsArray($request);

        $this->assertTrue($request['properties']['credential']['x-secret'] ?? false);
        $this->assertSame([1, 512], [$request['properties']['credential']['minLength'], $request['properties']['credential']['maxLength']]);
        $this->assertArrayNotHasKey('x-secret', $request['properties']['action']);
        $this->assertSame(['action'], $request['required'], 'A credential, or a person asked about, is sent.');
        $answer = $contract['components']['schemas']['accessCheckResult'] ?? null;
        $this->assertIsArray($answer);
        $this->assertSame(['allowed', 'reason', 'line1', 'line2', 'sessionId', 'seconds', 'missingAgreements'], $answer['required']);

        $client = (string) file_get_contents($root.'/referenceFrontend/app/ApiClient/CheckAccessRequest.php');
        $this->assertStringContainsString('#[\SensitiveParameter] public string|Omitted $credential = Omitted::Field,', $client);
        $this->assertStringContainsString('public function checkAccess(#[\SensitiveParameter] CheckAccessRequest $body)', (string) file_get_contents($root.'/referenceFrontend/app/ApiClient/ApiClient.php'));
    }
}
