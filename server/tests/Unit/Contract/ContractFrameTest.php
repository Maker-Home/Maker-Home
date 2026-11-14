<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Support\Contract\ContractFrame;
use PHPUnit\Framework\TestCase;

/**
 * What the contract promises a stranger beside its operations (docs/design.md APP-2, API-2, API-9,
 * SEC-49, LOG-2): how long a version keeps working once its replacement is announced, the origin rule
 * and the frontend's request id, in the frame the generator writes and in the contract that is served.
 */
final class ContractFrameTest extends TestCase
{
    public function test_the_description_promises_twelve_months_for_a_version_after_its_replacement_is_announced(): void
    {
        $this->assertStringContainsString('keeps working, unchanged, for twelve months from the day of that'."\nannouncement", ContractFrame::DESCRIPTION);
    }

    public function test_the_description_states_the_origin_rule_and_the_frontends_request_id(): void
    {
        $this->assertStringContainsString('`Access-Control-Allow-Origin: *`', ContractFrame::DESCRIPTION);
        $this->assertStringContainsString('carries no such header', ContractFrame::DESCRIPTION);
        $this->assertStringContainsString('A frontend may send the id of its', ContractFrame::DESCRIPTION);
    }

    public function test_the_served_contract_carries_the_same_description(): void
    {
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($contract);
        $this->assertSame(ContractFrame::DESCRIPTION, $contract['info']['description'] ?? null);
    }
}
