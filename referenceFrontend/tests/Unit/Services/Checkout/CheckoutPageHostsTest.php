<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Checkout;

use App\ApiClient\CheckoutsHosts;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Checkout\CheckoutPageHosts;
use App\Support\SystemRandomSource;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * The one place the content security policy is loosened (docs/design.md SEC-18, PAY-2; decision 58 of
 * the phase 2 plan): a page under /checkout allows over HTTPS the hosts its checkout's answers named, as the
 * server names them, each under its own directive, and nothing else; any other page keeps the strict policy whatever its request carries.
 */
final class CheckoutPageHostsTest extends TestCase
{
    public function test_a_checkout_page_allows_each_named_host_under_its_own_directive_alone(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(['js.pay.example.com'], ['frames.pay.example.com'], ['api.pay.example.com'], ['img.pay.example.com'], ['css.pay.example.com'], ['fonts.pay.example.com']));

        $this->assertSame(
            "default-src 'self'; script-src 'self' https://js.pay.example.com; frame-src 'self' https://frames.pay.example.com; connect-src 'self' https://api.pay.example.com; "
            ."img-src 'self' data: https://img.pay.example.com; style-src 'self' https://css.pay.example.com; font-src 'self' https://fonts.pay.example.com; "
            ."object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            CheckoutPageHosts::for($request),
        );
    }

    public function test_two_answers_hosts_are_joined_once_each(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(['js.pay.example.com'], [], [], [], [], []), new CheckoutsHosts(['JS.pay.example.com', 'two.pay.example.com'], [], [], [], [], []));

        $this->assertStringContainsString("script-src 'self' https://js.pay.example.com https://two.pay.example.com;", CheckoutPageHosts::for($request));
    }

    public function test_what_is_not_a_host_s_name_is_never_let_in(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(["'unsafe-inline'", 'http://plain.example.com', 'https://scheme.example.com', 'pay.example.com/path', 'port.example.com:8443', '*', 'a.example.com; script-src *', 'data:', 'localhost', 'ok.example.com'], [], [], [], [], []));

        $policy = CheckoutPageHosts::for($request);

        $this->assertStringContainsString("script-src 'self' https://ok.example.com;", $policy);
        foreach (["'unsafe-inline'", 'plain.example.com', 'scheme.example.com', '/path', ':8443', 'script-src *', "script-src 'self' data:", 'localhost'] as $refused) {
            $this->assertStringNotContainsString($refused, $policy);
        }
    }

    public function test_a_wildcard_is_let_in_only_before_two_labels(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(['*.com', '*.*.example.com', '*.pay.example.com', '*.example.org'], [], [], [], [], []));

        $policy = CheckoutPageHosts::for($request);

        $this->assertStringContainsString("script-src 'self' https://*.pay.example.com https://*.example.org;", $policy);
        $this->assertStringNotContainsString('https://*.com', $policy);
        $this->assertStringNotContainsString('*.*', $policy);
    }

    public function test_a_checkout_page_that_names_no_host_has_the_strict_policy(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts([], [], [], [], [], []));

        $this->assertSame(ContentSecurityHeaders::POLICY, CheckoutPageHosts::for($request));
    }

    public function test_no_page_outside_checkout_is_loosened_whatever_its_request_carries(): void
    {
        foreach (['/portal/payments', '/pay/Kq7mZx2NvR9tLb4WpY8sHd', '/checkoutx', '/', '/admin'] as $path) {
            $request = Request::create($path);
            CheckoutPageHosts::allow($request, new CheckoutsHosts(['js.pay.example.com'], [], [], [], [], []));
            $request->attributes->set(CheckoutPageHosts::ATTRIBUTE, ['script' => ['https://planted.example.com']]);

            $this->assertSame(ContentSecurityHeaders::POLICY, CheckoutPageHosts::for($request), $path.' keeps the strict policy.');
        }
    }

    public function test_a_nonce_kept_for_a_checkout_page_is_named_in_its_scripts_and_styles_alone(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(['js.pay.example.com'], ['frames.pay.example.com'], [], [], [], []));
        CheckoutPageHosts::allowNonce($request, 'AAECAwQFBgcICQoLDA0ODw==');

        $this->assertSame(
            "default-src 'self'; script-src 'self' https://js.pay.example.com 'nonce-AAECAwQFBgcICQoLDA0ODw=='; frame-src 'self' https://frames.pay.example.com; connect-src 'self'; "
            ."img-src 'self' data:; style-src 'self' 'nonce-AAECAwQFBgcICQoLDA0ODw=='; font-src 'self'; "
            ."object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            CheckoutPageHosts::for($request),
        );
        $this->assertStringNotContainsString('unsafe-inline', CheckoutPageHosts::for($request));
    }

    public function test_a_checkout_page_that_keeps_no_nonce_has_its_policy_as_before_byte_for_byte(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(['js.pay.example.com'], ['frames.pay.example.com'], [], [], [], []));

        $this->assertSame(
            "default-src 'self'; script-src 'self' https://js.pay.example.com; frame-src 'self' https://frames.pay.example.com; connect-src 'self'; "
            ."img-src 'self' data:; style-src 'self'; font-src 'self'; "
            ."object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            CheckoutPageHosts::for($request),
        );
        $this->assertStringNotContainsString('nonce', CheckoutPageHosts::for($request));
    }

    public function test_a_value_not_of_a_nonce_s_form_is_never_written_into_the_policy(): void
    {
        foreach (["abc'; script-src *", 'short', "AAECAwQFBgcICQoLDA0ODw== 'unsafe-inline'", ''] as $given) {
            $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
            CheckoutPageHosts::allowNonce($request, $given);

            $this->assertSame(ContentSecurityHeaders::POLICY, CheckoutPageHosts::for($request));
        }
    }

    public function test_no_page_outside_checkout_is_given_a_nonce_whatever_its_request_carries(): void
    {
        foreach (['/portal/payments', '/checkoutx', '/'] as $path) {
            $request = Request::create($path);
            CheckoutPageHosts::allowNonce($request, 'AAECAwQFBgcICQoLDA0ODw==');
            $request->attributes->set(CheckoutPageHosts::NONCE, 'AAECAwQFBgcICQoLDA0ODw==');

            $this->assertSame(ContentSecurityHeaders::POLICY, CheckoutPageHosts::for($request), $path.' keeps the strict policy.');
        }
    }

    public function test_a_nonce_is_sixteen_bytes_of_the_random_source_in_base_64_and_new_each_time(): void
    {
        $this->assertSame(base64_encode(implode('', array_map(chr(...), range(0, 15)))), CheckoutPageHosts::makeNonce(new FixedRandomSource));
        $system = new SystemRandomSource;
        $first = CheckoutPageHosts::makeNonce($system);

        $this->assertSame(24, strlen($first));
        $this->assertNotSame($first, CheckoutPageHosts::makeNonce($system));
    }

    public function test_only_a_data_name_of_lower_case_letters_digits_and_hyphens_is_taken_as_the_nonce_s_attribute(): void
    {
        $this->assertSame('data-csp-nonce', CheckoutPageHosts::nonceAttribute('data-csp-nonce'));
        $this->assertSame('data-n0nce', CheckoutPageHosts::nonceAttribute('data-n0nce'));
        $this->assertSame('data-'.str_repeat('a', 59), CheckoutPageHosts::nonceAttribute('data-'.str_repeat('a', 59)));
        foreach ([null, '', 'nonce', 'onload', 'data-', 'data--x', 'data-CSP', 'data-a b', 'data-x="y"', "data-x\n", 'data-x>', 'xdata-x', 'data-'.str_repeat('a', 60)] as $given) {
            $this->assertNull(CheckoutPageHosts::nonceAttribute($given), var_export($given, true).' is not taken.');
        }
    }
}
