<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * No path of a sign-in page carries a secret (docs/design.md SEC-32, R191, LOG-3): a path parameter of a
 * page is a record's id and nothing else, and a link's secret travels in the query string, so whatever
 * records a path records no secret.
 */
final class PagePathsTest extends TestCase
{
    public function test_every_path_parameter_of_a_sign_in_page_is_a_records_id(): void
    {
        $pages = 0;
        $notIds = [];
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! str_starts_with($route->uri(), 'signIn') || $route->isFallback) {
                continue;
            }
            $pages++;
            foreach ($route->parameterNames() as $name) {
                if (preg_match('/^[a-z][A-Za-z]*Id$/', $name) !== 1) {
                    $notIds[] = $route->methods()[0].' '.$route->uri().': '.$name;
                }
            }
        }

        $this->assertGreaterThan(30, $pages, 'The sign-in pages are on the router.');
        $this->assertSame([], $notIds, 'A path parameter of a sign-in page that is not a record\'s id.');
    }

    public function test_a_links_secret_travels_in_the_query_string(): void
    {
        $address = (new SignInPagesAddresses('https://server.example.org/'))->link('aSecretOfFortyThreeCharactersWrittenInBase64');

        $this->assertSame('/signIn/links', parse_url($address, PHP_URL_PATH));
        $this->assertSame('secret=aSecretOfFortyThreeCharactersWrittenInBase64', parse_url($address, PHP_URL_QUERY));
    }
}
