<?php

declare(strict_types=1);

namespace Tests\Unit\People;

use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Http\Resources\People\Suspension;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedPermissionAnswer;

/**
 * A suspension names who suspended by that person's summary, judged for that person (docs/design.md
 * MEM-10, SEC-10): whole where the caller may see their name, and null where the caller may not, with
 * the rest of the suspension answered.
 */
final class SuspensionAnswerTest extends TestCase
{
    private ScriptedPermissionAnswer $permissions;

    private Caller $caller;

    private PublicId $suspender;

    #[\Override]
    protected function setUp(): void
    {
        $this->permissions = new ScriptedPermissionAnswer;
        $this->caller = new Caller(CredentialType::Token, PublicId::fromBits(str_repeat("\1", 16)), PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::Everything]);
        $this->suspender = PublicId::fromBits(str_repeat("\3", 16));
    }

    public function test_who_suspended_is_their_summary_where_the_caller_may_see_their_name(): void
    {
        $this->permissions->see(PublicId::fromBits(str_repeat("\1", 16)), $this->suspender, VisibilityClass::Name);

        $fields = (new AnswerWriter($this->permissions))->fields($this->suspension(), $this->caller);

        $this->assertEquals((object) ['id' => $this->suspender->value, 'name' => 'Sample Admin'], ApiTestCase::withoutTags($fields['suspendedBy'] ?? null));
        $this->assertSame('Left the door propped open.', $fields['reason'] ?? null);
    }

    public function test_who_suspended_is_null_where_the_caller_may_not_see_their_name_and_the_rest_is_answered(): void
    {
        $fields = (new AnswerWriter($this->permissions))->fields($this->suspension(), $this->caller);

        $this->assertArrayHasKey('suspendedBy', $fields);
        $this->assertNull($fields['suspendedBy']);
        $this->assertSame('Left the door propped open.', $fields['reason'] ?? null);
    }

    /**
     * A suspension by the sample suspender.
     */
    private function suspension(): Suspension
    {
        return new Suspension('Left the door propped open.', new \DateTimeImmutable, new PersonSummary($this->suspender, 'Sample Admin'), null);
    }
}
