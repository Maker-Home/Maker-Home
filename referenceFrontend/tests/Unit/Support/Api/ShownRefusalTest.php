<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Api;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;

final class ShownRefusalTest extends TestCase
{
    public function test_it_keeps_the_code_the_message_and_the_fields_and_never_the_developers_message(): void
    {
        $shown = ShownRefusal::of(Refusal::fromArray(['error' => [
            'code' => 'malformed',
            'message' => 'Check the email address.',
            'devMessage' => 'The field email failed the rule email.',
            'fields' => ['email' => 'This is not an email address.'],
        ]]));

        $this->assertSame('malformed', $shown->code);
        $this->assertSame(RefusalCode::Malformed, $shown->knownCode());
        $this->assertSame('Check the email address.', $shown->message);
        $this->assertTrue($shown->concerns('email'));
        $this->assertFalse($shown->concerns('name'));
        $this->assertStringNotContainsString('failed the rule', serialize($shown));
    }

    public function test_a_code_this_client_does_not_know_is_kept_as_text(): void
    {
        $shown = new ShownRefusal('newerCode', 'Not now.');

        $this->assertNull($shown->knownCode());
        $this->assertSame([], $shown->fields);
    }
}
