<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A path is lowercase words with hyphens (docs/design.md POR-24; docs/codingStandards.md, Pages): every
 * segment of every route of the frontend is lowercase letters and digits with hyphens between the words,
 * `sign-in`; a file's name, the same with its extension, `service-worker.js`; or a parameter, `{sessionId}`
 * or `{slug?}`, which may carry an extension, `{size}.png`. The one segment that is none of these is
 * `.well-known`, which the standard for a site's well-known files names. A link to a program's page or a
 * session's page is made by App\Support\Addresses\Addresses alone, which writes the words of the title after
 * the id: no other file under app/ or resources/ calls `route()` with the name of either page. A result
 * has no address (docs/codingStandards.md, Pages): no path ends in a word that names one, since a press
 * draws what it did on its form's own page and a link that does not work says so at its own address.
 *
 * It holds a rule over every route, so it is in the group rules, which `mh test rules` runs before every
 * change is landed.
 */
#[Group('rules')]
final class RouteNamesTest extends TestCase
{
    /** A segment of a path: words, a file's name, or a parameter, which may carry an extension. */
    private const string SEGMENT = '/^(?:[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z]+)?|\{[a-zA-Z]+\??\}(?:\.[a-z]+)?)$/';

    /** The segment the standard for well-known files names. */
    private const string WELL_KNOWN = '.well-known';

    /** The pages whose address carries the words of a title, which only the helper links to. */
    private const array WORDS_PAGES = ['public.classes.program', 'sessions.show', 'portal.classes.program'];

    /** The last segments that name a result, which no path ends in. */
    private const array RESULT_WORDS = ['not-working', 'link-sent', 'link-not-working', 'emailed-link', 'address-confirmed', 'address-undone', 'message-address-confirmed', 'not-finished', 'again', 'link-opened'];

    /** The one file that names them. */
    private const string HELPER = 'app/Support/Addresses/Addresses.php';

    public function test_every_segment_of_every_route_is_lowercase_words_with_hyphens_a_files_name_or_a_parameter(): void
    {
        $uris = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $uris[] = $route->uri();
        }
        $this->assertContains('sign-in', $uris, 'The walk reads the routes there are.');

        $broken = array_values(array_filter($uris, static fn (string $uri): bool => self::breaks($uri) !== []));

        $this->assertSame([], $broken, 'Each of these has a segment that is not lowercase words with hyphens. Name the path in words with hyphens, and keep the route\'s name as it is.');
    }

    public function test_no_file_but_the_helper_calls_route_with_the_name_of_a_programs_or_a_sessions_page(): void
    {
        $names = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), self::WORDS_PAGES));
        $call = '/route\(\s*[\'"](?:'.$names.')[\'"]/';
        $found = [];
        $read = 0;
        foreach (['app', 'resources'] as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($folder), \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = substr($file->getPathname(), strlen(base_path()) + 1);
                if (! str_ends_with($path, '.php') || $path === self::HELPER) {
                    continue;
                }
                $read++;
                if (preg_match($call, (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = $path;
                }
            }
        }
        $this->assertGreaterThan(100, $read, 'The walk reads the files there are.');
        $this->assertSame(1, preg_match($call, (string) file_get_contents(base_path(self::HELPER))), 'The helper itself is what the check finds.');

        $this->assertSame([], $found, 'Each of these links to a program\'s or a session\'s page by route(). Make the link with App\Support\Addresses\Addresses, which writes the words after the id.');
    }

    public function test_no_path_ends_in_a_word_that_names_a_result(): void
    {
        $uris = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $uris[] = $route->uri();
        }
        $this->assertContains('sign-in/link', $uris, 'The walk reads the routes there are.');
        $this->assertTrue(self::namesAResult('sign-in/link-sent'), 'The check finds a path that ends in a result.');
        $this->assertFalse(self::namesAResult('sign-in/link-request'), 'The check passes a path whose words only start like one.');

        $found = array_values(array_filter($uris, static fn (string $uri): bool => self::namesAResult($uri)));

        $this->assertSame([], $found, 'Each of these is the address of a result. Draw the result on the form\'s own page, kept for one request, or at the link\'s own address.');
    }

    public function test_the_check_refuses_a_word_with_a_capital_and_passes_words_files_and_parameters(): void
    {
        $this->assertSame(['signIn'], self::breaks('signIn/link'));
        $this->assertSame(['noShowAppeals', 'notWorking'], self::breaks('noShowAppeals/notWorking'));
        $this->assertSame(['serviceWorker.js'], self::breaks('portal/serviceWorker.js'));
        $this->assertSame(['sign_in'], self::breaks('sign_in'));
        $this->assertSame([], self::breaks('portal/security/second-factors/authenticator-set-ups/{setUpId}'));
        $this->assertSame([], self::breaks('portal/service-worker.js'));
        $this->assertSame([], self::breaks('organization/logos/{organizationLogoId}/icon/{size}.png'));
        $this->assertSame([], self::breaks('classes/{programId}/{slug?}'));
        $this->assertSame([], self::breaks('.well-known/security.txt'));
        $this->assertSame([], self::breaks('/'));
    }

    /**
     * Whether a route's path ends in a word that names a result.
     */
    private static function namesAResult(string $uri): bool
    {
        $segments = explode('/', trim($uri, '/'));

        return in_array(end($segments), self::RESULT_WORDS, true);
    }

    /**
     * The segments of a route's path that break the rule.
     *
     * @return list<string>
     */
    private static function breaks(string $uri): array
    {
        $broken = [];
        foreach (explode('/', trim($uri, '/')) as $segment) {
            if ($segment !== '' && $segment !== self::WELL_KNOWN && preg_match(self::SEGMENT, $segment) !== 1) {
                $broken[] = $segment;
            }
        }

        return $broken;
    }
}
