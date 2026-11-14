<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The plugin's own checkout script, read as text (docs/design.md PAY-1, PAY-2): the gateway frames the
 * card's number and security code, and the expiry and the postal code are plain fields the script draws,
 * which carry no name, so no form of the page ever sends them; the script sends nothing itself, the
 * gateway's own script sending all four to the gateway; and what it hands the frontend is the token and
 * the checkout's id, and nothing typed. No page loads the script yet, so what a browser does with it is
 * for a browser test once the checkout page exists.
 */
final class CheckoutScriptTest extends TestCase
{
    /**
     * No field it draws carries a name, so no form sends what was typed in it.
     */
    public function test_no_field_it_draws_carries_a_name_so_no_form_sends_what_was_typed_in_it(): void
    {
        $script = self::script();

        $this->assertSame(1, substr_count($script, "document.createElement('input')"), 'One function draws every plain field.');
        $this->assertSame(3, preg_match_all('/[:=]\s*input\(element, /', $script), 'It draws the expiry month, the expiry year and the postal code.');
        $this->assertDoesNotMatchRegularExpression('/\.name\s*=|setAttribute\(\s*[\'"](name|form)[\'"]|\.form\s*=/', $script);
        $this->assertDoesNotMatchRegularExpression('/createElement\(\s*[\'"]form[\'"]/', $script);
    }

    /**
     * The gateway frames the number and the security code and nothing else.
     */
    public function test_the_gateway_frames_the_number_and_the_security_code_and_nothing_else(): void
    {
        preg_match_all("/input:\s*\{\s*type:\s*'([a-z_]+)'\s*\}/", self::script(), $types);

        $this->assertSame(['credit_card_number', 'cvv'], $types[1]);
    }

    /**
     * It sends nothing itself and hands back only the token and the checkout.
     */
    public function test_it_sends_nothing_itself_and_hands_back_only_the_token_and_the_checkout(): void
    {
        $script = self::script();

        $this->assertDoesNotMatchRegularExpression('/\bfetch\s*\(|XMLHttpRequest|sendBeacon|WebSocket|EventSource|\.submit\s*\(|\.action\s*=|localStorage|sessionStorage|document\.cookie/', $script);
        preg_match_all('/return\s+\{[^}]*\}/', $script, $objects);
        $this->assertSame(['return { token: result.id, checkout: checkout }'], $objects[0], 'The entry is the token and the checkout\'s id, and holds nothing typed.');
    }

    /**
     * The script as the frontend serves it.
     */
    private static function script(): string
    {
        return (string) file_get_contents(dirname(__DIR__).'/checkout.js');
    }
}
