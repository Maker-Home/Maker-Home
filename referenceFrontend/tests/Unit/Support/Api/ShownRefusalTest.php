<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Api;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;

/**
 * A shown refusal keeps the code, the message and the fields and never the developer's message, keeps a code this
 * client does not know as text, and leaves out only the fields named.
 */
final class ShownRefusalTest extends TestCase
{
    public function test_it_keeps_the_code_the_message_and_the_fields_and_never_the_developers_message(): void
    {
        $shown = ShownRefusal::of(Refusal::fromArray(['error' => [
            'code' => 'invalidArgument',
            'message' => 'Check the email address.',
            'devMessage' => 'The field email failed the rule email.',
            'fields' => ['email' => 'This is not an email address.'],
        ]]));

        $this->assertSame('invalidArgument', $shown->code);
        $this->assertSame(RefusalCode::InvalidArgument, $shown->knownCode());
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

    public function test_without_fields_leaves_out_only_the_fields_named_and_keeps_the_rest(): void
    {
        $shown = new ShownRefusal('invalidArgument', 'Check the form.', ['agreed' => 'Tick this box.', 'other' => 'Not right.'], 'some.permission');

        $kept = $shown->withoutFields(['agreed', 'nameAsSigned']);

        $this->assertSame(['other' => 'Not right.'], $kept->fields);
        $this->assertSame(['invalidArgument', 'Check the form.', 'some.permission'], [$kept->code, $kept->message, $kept->permission]);
        $this->assertSame(['agreed' => 'Tick this box.', 'other' => 'Not right.'], $shown->fields, 'The refusal itself is unchanged.');
    }
}
