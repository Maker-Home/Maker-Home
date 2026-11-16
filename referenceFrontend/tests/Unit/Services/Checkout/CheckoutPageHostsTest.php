<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Checkout;

use App\ApiClient\CheckoutsHosts;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Checkout\CheckoutPageHosts;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The one place the content security policy is loosened (docs/design.md SEC-18, PAY-2; decision 58 of
 * the phase 2 plan): a page under /checkout allows the HTTPS hosts its checkout's answers named, each under
 * its own directive, and nothing else; any other page keeps the strict policy whatever its request carries.
 */
final class CheckoutPageHostsTest extends TestCase
{
    public function test_a_checkout_page_allows_each_named_host_under_its_own_directive_alone(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(['https://js.pay.example.com'], ['https://frames.pay.example.com'], ['https://api.pay.example.com:8443'], ['https://img.pay.example.com'], ['https://css.pay.example.com'], ['https://fonts.pay.example.com']));

        $this->assertSame(
            "default-src 'self'; script-src 'self' https://js.pay.example.com; frame-src 'self' https://frames.pay.example.com; connect-src 'self' https://api.pay.example.com:8443; "
            ."img-src 'self' data: https://img.pay.example.com; style-src 'self' https://css.pay.example.com; font-src 'self' https://fonts.pay.example.com; "
            ."object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            CheckoutPageHosts::for($request),
        );
    }

    public function test_two_answers_hosts_are_joined_once_each(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(['https://js.pay.example.com'], [], [], [], [], []), new CheckoutsHosts(['https://JS.pay.example.com', 'https://two.pay.example.com'], [], [], [], [], []));

        $this->assertStringContainsString("script-src 'self' https://js.pay.example.com https://two.pay.example.com;", CheckoutPageHosts::for($request));
    }

    public function test_what_is_not_an_https_host_is_never_let_in(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(["'unsafe-inline'", 'http://plain.example.com', 'https://pay.example.com/path', '*', 'https://a.example.com; script-src *', 'data:', 'https://ok.example.com'], [], [], [], [], []));

        $policy = CheckoutPageHosts::for($request);

        $this->assertStringContainsString("script-src 'self' https://ok.example.com;", $policy);
        foreach (["'unsafe-inline'", 'plain.example.com', '/path', 'script-src *', "script-src 'self' data:"] as $refused) {
            $this->assertStringNotContainsString($refused, $policy);
        }
    }

    public function test_a_wildcard_is_let_in_only_before_two_labels(): void
    {
        $request = Request::create('/checkout/Kq7mZx2NvR9tLb4WpY8sHd');
        CheckoutPageHosts::allow($request, new CheckoutsHosts(['https://*.com', 'https://*.com:443', 'https://*.pay.example.com', 'https://*.example.org'], [], [], [], [], []));

        $policy = CheckoutPageHosts::for($request);

        $this->assertStringContainsString("script-src 'self' https://*.pay.example.com https://*.example.org;", $policy);
        $this->assertStringNotContainsString('https://*.com', $policy);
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
            CheckoutPageHosts::allow($request, new CheckoutsHosts(['https://js.pay.example.com'], [], [], [], [], []));
            $request->attributes->set(CheckoutPageHosts::ATTRIBUTE, ['script' => ['https://planted.example.com']]);

            $this->assertSame(ContentSecurityHeaders::POLICY, CheckoutPageHosts::for($request), $path.' keeps the strict policy.');
        }
    }
}
