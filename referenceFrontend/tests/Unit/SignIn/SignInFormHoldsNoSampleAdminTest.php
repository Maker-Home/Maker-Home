<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use PHPUnit\Framework\TestCase;

/**
 * The frontend's sign-in code and pages hold nothing of the development machine's sample admins
 * (docs/design.md OPS-37, D199): their addresses, short names, names and passwords reach the server as
 * any typed value does, and only the server knows them.
 */
final class SignInFormHoldsNoSampleAdminTest extends TestCase
{
    /** The places the sign-in's code and pages are in, under the frontend's root. */
    private const array PLACES = ['app/Http/Controllers/SignIn', 'app/Services/SignIn', 'app/Support/SignIn', 'resources/views/signIn'];

    public function test_no_sign_in_controller_service_or_page_names_a_sample_admins_address_short_name_or_password(): void
    {
        $read = 0;
        foreach (self::PLACES as $place) {
            foreach (glob(dirname(__DIR__, 3).'/'.$place.'/*.php') ?: [] as $file) {
                $text = (string) file_get_contents($file);
                $read++;
                foreach (['admin' => 'Sample Admin', 'membership' => 'Sample Membership'] as $shortName => $name) {
                    $this->assertStringNotContainsStringIgnoringCase($shortName.'@example.org', $text, $file);
                    $this->assertStringNotContainsString($name, $text, $file);
                    $this->assertDoesNotMatchRegularExpression('/[\'"=]'.$shortName.'[\'"]/i', $text, $file);
                }
            }
        }
        $this->assertGreaterThan(10, $read, 'The places hold the sign-in\'s files.');
    }
}
