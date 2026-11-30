<?php

declare(strict_types=1);

namespace Tests\Unit\People;

use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Http\Resources\People\Suspension;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedPermissionAnswer;

/**
 * A suspension names who suspended by a reference to that person (docs/design.md MEM-10, SEC-10): given
 * to a person signed in, who need read nothing of them, and null for a caller not signed in who sees
 * nothing of them, with the rest of the suspension answered.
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

    public function test_who_suspended_is_named_to_a_person_signed_in(): void
    {
        $fields = (new AnswerWriter($this->permissions))->fields($this->suspension(), $this->caller);

        $this->assertEquals((object) ['id' => $this->suspender->value, 'name' => 'Sample Admin'], ApiTestCase::withoutTags($fields['suspendedBy'] ?? null));
        $this->assertSame('Left the door propped open.', $fields['reason'] ?? null);
    }

    public function test_who_suspended_is_null_for_a_caller_not_signed_in_who_sees_nothing_of_them_and_the_rest_is_answered(): void
    {
        $link = new Caller(CredentialType::Link, PublicId::fromBits(str_repeat("\1", 16)), PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::PayLink]);

        $fields = (new AnswerWriter($this->permissions))->fields($this->suspension(), $link);

        $this->assertArrayHasKey('suspendedBy', $fields);
        $this->assertNull($fields['suspendedBy']);
        $this->assertSame('Left the door propped open.', $fields['reason'] ?? null);
    }

    /**
     * A suspension by the sample suspender.
     */
    private function suspension(): Suspension
    {
        return new Suspension('Left the door propped open.', new \DateTimeImmutable, Reference::of((new Person)->forceFill(['public_id' => $this->suspender->value, 'display_name' => 'Sample Admin'])), null);
    }
}
