<?php

declare(strict_types=1);

namespace Tests\Unit\TestSupport;

use PHPUnit\Framework\TestCase;
use Tests\Support\ContractAnswers;
use Tests\Support\ScriptedApiTransport;

/**
 * The check the scripted transports make of every answer a test scripts: what the contract gives passes, and a status,
 * a refusal code or a body it does not give is named (API-1).
 */
final class ContractAnswersTest extends TestCase
{
    private const string SETTING = '{"key":"organization.name","etag":"\\"r0123456789abcdef0123456789abcdef\\"","group":"sysSettings","secret":false,"hasValue":true,"type":"text","keyed":false,"pluginCapability":null,"transportSetting":null,"itemType":null,"value":"A place","updatedAt":null,"default":""}';

    public function test_an_answer_the_contract_gives_passes(): void
    {
        $this->assertNull(ContractAnswers::problem('GET', '/api/v1/settings/organization.name', 200, self::SETTING));
        $this->assertNull(ContractAnswers::problem('DELETE', '/api/v1/settings/organization.name', 200, self::SETTING));
        $this->assertNull(ContractAnswers::problem('DELETE', '/api/v1/roles/RoleRole', 204, ''));
        $this->assertNull(ContractAnswers::problem('PUT', '/api/v1/settings/organization.name', 400, self::refusal('invalidArgument')));
        $this->assertNull(ContractAnswers::problem('PUT', '/api/v1/settings/organization.name', 403, self::refusal('reauthenticationNeeded')));
        $this->assertNull(ContractAnswers::problem('GET', '/api/v1/settings', 200, '{"items":['.self::SETTING.'],"nextCursor":null,"previousCursor":null}'));
    }

    public function test_a_status_the_operation_does_not_answer_is_named(): void
    {
        $problem = ContractAnswers::problem('GET', '/api/v1/settings/organization.name', 422, self::refusal('invalidArgument'));

        $this->assertSame('readSetting does not answer 422; it answers 200, 400, 401, 403, 404, 413, 429, 500, 503.', $problem);
    }

    public function test_a_refusal_code_its_status_does_not_carry_is_named(): void
    {
        $this->assertStringContainsString('not \'notFound\'', (string) ContractAnswers::problem('PUT', '/api/v1/settings/organization.name', 400, self::refusal('notFound')));
        $this->assertStringContainsString('not \'stillDependedOn\'', (string) ContractAnswers::problem('PATCH', '/api/v1/settings/organization.name', 422, self::refusal('stillDependedOn')));
    }

    public function test_a_body_its_schema_does_not_describe_is_named(): void
    {
        $missing = ContractAnswers::problem('GET', '/api/v1/settings/organization.name', 200, '{"key":"organization.name","etag":"\\"r0123456789abcdef0123456789abcdef\\"","group":"sysSettings","secret":false,"hasValue":true,"keyed":false,"pluginCapability":null,"transportSetting":null,"itemType":null,"value":"A place","updatedAt":null,"default":""}');
        $undeclared = ContractAnswers::problem('GET', '/api/v1/settings/organization.name', 200, substr(self::SETTING, 0, -1).',"structured":false}');
        $wrongType = ContractAnswers::problem('GET', '/api/v1/settings/organization.name', 200, str_replace('"hasValue":true', '"hasValue":"yes"', self::SETTING));
        $notInList = ContractAnswers::problem('GET', '/api/v1/settings/organization.name', 200, str_replace('"type":"text"', '"type":"colour"', self::SETTING));
        $listForObject = ContractAnswers::problem('GET', '/api/v1/settings', 200, '{"items":[[]],"nextCursor":null,"previousCursor":null}');

        $this->assertSame('readSetting 200: the body has no type.', $missing);
        $this->assertSame('readSetting 200: the body has structured, which the contract does not declare.', $undeclared);
        $this->assertSame('readSetting 200: the body.hasValue is string, where the contract has boolean.', $wrongType);
        $this->assertSame('readSetting 200: the body.type is \'colour\', which is not one of its values.', $notInList);
        $this->assertSame('listSettings 200: the body.items[0] is array, where the contract has object.', $listForObject);
    }

    public function test_a_call_to_no_operation_is_named(): void
    {
        $this->assertSame('no operation of the contract has this method and path.', ContractAnswers::problem('POST', '/api/v1/settings/organization.name/somewhere', 200, '{}'));
    }

    public function test_the_scripted_transport_refuses_to_script_what_the_contract_does_not_give(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('readSetting does not answer 422');

        (new ScriptedApiTransport)->respond('GET', '/api/v1/settings/organization.name', 422, ['error' => ['code' => 'invalidArgument', 'message' => 'No.', 'devMessage' => 'No.', 'fields' => new \stdClass]]);
    }

    /**
     * A refusal as the API writes one.
     *
     * @param  string  $code  Its code.
     */
    private static function refusal(string $code): string
    {
        return '{"error":{"code":"'.$code.'","message":"No.","devMessage":"No.","fields":{}}}';
    }
}
