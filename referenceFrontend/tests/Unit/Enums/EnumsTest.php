<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\AddressVoucher;
use App\Enums\EnvironmentName;
use App\Enums\SignInRefusal;
use PHPUnit\Framework\TestCase;

final class EnumsTest extends TestCase
{
    public function test_an_environment_is_read_by_laravels_names(): void
    {
        $this->assertSame(EnvironmentName::Local, EnvironmentName::fromVariable('local'));
        $this->assertSame(EnvironmentName::Testing, EnvironmentName::fromVariable('testing'));
        $this->assertSame(EnvironmentName::Production, EnvironmentName::fromVariable('production'));
    }

    public function test_an_unset_or_unknown_environment_is_production(): void
    {
        $this->assertSame(EnvironmentName::Production, EnvironmentName::fromVariable(null));
        $this->assertSame(EnvironmentName::Production, EnvironmentName::fromVariable(''));
        $this->assertSame(EnvironmentName::Production, EnvironmentName::fromVariable('Local'));
    }

    public function test_only_production_leaves_out_the_pages_for_developers(): void
    {
        $this->assertTrue(EnvironmentName::Local->servesDevelopmentPages());
        $this->assertTrue(EnvironmentName::Testing->servesDevelopmentPages());
        $this->assertFalse(EnvironmentName::Production->servesDevelopmentPages());
    }

    public function test_every_sign_in_refusal_has_a_sentence_for_the_person(): void
    {
        foreach (SignInRefusal::cases() as $refusal) {
            $this->assertMatchesRegularExpression('/^[A-Z].*\.$/', $refusal->message(), $refusal->name);
        }
        $this->assertStringContainsString('Try again', SignInRefusal::Unavailable->message());
        $this->assertStringContainsString('Sign in again', SignInRefusal::Refused->message());
    }

    public function test_the_voucher_values_are_the_ones_the_cases_file_names(): void
    {
        $this->assertSame(['none', 'front'], array_map(static fn (AddressVoucher $voucher): string => $voucher->value, AddressVoucher::cases()));
    }
}
