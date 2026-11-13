<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\RefusalKind;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

final class RefusalTest extends TestCase
{
    public function test_a_refusal_carries_its_code_as_the_api_writes_it(): void
    {
        $refused = new Refusal(RefusalCode::Malformed, 'For the person.', 'For the developer.', ['personId' => 'Not an id.']);

        $this->assertSame('malformed', $refused->codeText());
        $this->assertSame('For the person.', $refused->message);
        $this->assertSame('For the developer.', $refused->devMessage);
        $this->assertSame(['personId' => 'Not an id.'], $refused->fields);
    }

    public function test_the_kind_comes_from_the_code(): void
    {
        $refused = new Refusal(RefusalCode::Malformed, 'm', 'd');

        $this->assertSame(RefusalKind::Malformed, $refused->kind());
        $this->assertSame([], $refused->fields);
    }

    public function test_every_core_code_is_lower_camel_case(): void
    {
        foreach (RefusalCode::cases() as $case) {
            $this->assertMatchesRegularExpression('/^[a-z][A-Za-z0-9]*$/', $case->value);
        }
    }
}
