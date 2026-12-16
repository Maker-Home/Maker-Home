<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Http\Middleware\ContentSecurityHeaders;
use App\Support\Admin\ApiDocumentationPage;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The API documentation page's policy (docs/design.md API-9, SEC-18): the strict policy with inline
 * styles allowed, for that one path alone, and nothing for any other path, whatever it looks like.
 */
final class ApiDocumentationPageTest extends TestCase
{
    public function test_the_page_is_given_the_strict_policy_with_inline_styles_alone(): void
    {
        $this->assertSame(ApiDocumentationPage::POLICY, ApiDocumentationPage::for(Request::create('/admin/api-documentation')));
        $this->assertSame(ApiDocumentationPage::POLICY, ApiDocumentationPage::for(Request::create('/admin/api-documentation?anything=1')));
        $this->assertSame(
            "default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; script-src 'self'; style-src 'self' 'unsafe-inline'; connect-src 'self'; font-src 'self'; "
            ."object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            ApiDocumentationPage::POLICY,
        );
        $this->assertSame(str_replace("style-src 'self';", "style-src 'self' 'unsafe-inline';", ContentSecurityHeaders::POLICY), ApiDocumentationPage::POLICY);
    }

    public function test_every_other_path_is_given_nothing(): void
    {
        foreach (['/', '/admin', '/admin/api-documentation/openapi.json', '/admin/apiDocumentation/x', '/admin/apiDocumentationMore', '/admin/APIDOCUMENTATION', '/portal/admin/apiDocumentation', '/checkout/admin/apiDocumentation'] as $path) {
            $this->assertNull(ApiDocumentationPage::for(Request::create($path)), $path);
        }
    }
}
