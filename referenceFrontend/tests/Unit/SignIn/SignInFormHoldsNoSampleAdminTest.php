<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use PHPUnit\Framework\TestCase;

/**
 * The frontend's sign-in code and pages hold nothing of the development machine's sample admin
 * (docs/design.md OPS-37, D199): its address, its short name or its password reach the server as any
 * typed value does, and only the server knows them.
 */
final class SignInFormHoldsNoSampleAdminTest extends TestCase
{
    /** The places the sign-in's code and pages are in, under the frontend's root. */
    private const array PLACES = ['app/Http/Controllers/SignIn', 'app/Services/SignIn', 'app/Support/SignIn', 'resources/views/signIn'];

    public function test_no_sign_in_controller_service_or_page_names_the_sample_admins_address_short_name_or_password(): void
    {
        $read = 0;
        foreach (self::PLACES as $place) {
            foreach (glob(dirname(__DIR__, 3).'/'.$place.'/*.php') ?: [] as $file) {
                $text = (string) file_get_contents($file);
                $read++;
                $this->assertStringNotContainsStringIgnoringCase('admin@example.org', $text, $file);
                $this->assertStringNotContainsString('Sample Admin', $text, $file);
                $this->assertDoesNotMatchRegularExpression('/[\'"=]admin[\'"]/i', $text, $file);
            }
        }
        $this->assertGreaterThan(10, $read, 'The places hold the sign-in\'s files.');
    }
}
