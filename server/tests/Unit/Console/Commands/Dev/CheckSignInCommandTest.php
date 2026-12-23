<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Dev;

use App\Enums\EnvironmentName;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SignInPages\SampleAdmin;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `mh dev check-sign-in` walks the frontend's sign-in at each address of a development site and names the step
 * that broke.
 */
final class CheckSignInCommandTest extends TestCase
{
    private const string SERVER = 'https://server.localhost:8192';

    private const string FRONTEND = 'https://frontend.localhost:8191';

    /** The steps, in order, as the command names them. */
    private const array STEPS = [
        'The frontend\'s sign-in form',
        'The password',
        'A signed-in page',
        'Signing out',
    ];

    private string $certificate = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->certificate = (string) tempnam(sys_get_temp_dir(), 'certificate');
        // The second address is the test's to give: the machine's own, from its environment, is not read.
        config(['app.url' => self::SERVER, 'app.development.second_address' => null]);
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Local));
    }

    #[\Override]
    protected function tearDown(): void
    {
        @unlink($this->certificate);
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: EnvironmentName}>
     */
    public static function otherEnvironments(): array
    {
        return ['a test run' => [EnvironmentName::Testing], 'production' => [EnvironmentName::Production]];
    }

    #[DataProvider('otherEnvironments')]
    public function test_it_is_refused_outside_a_developers_machine_and_sends_nothing(EnvironmentName $environment): void
    {
        Http::fake();
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment($environment));

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('is refused outside a developer\'s machine ('.$environment->value.')', $printed);
        Http::assertNothingSent();
    }

    public function test_a_missing_certificate_is_named_and_nothing_is_sent(): void
    {
        Http::fake();

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate.'.missing']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('There is no certificate at', $printed);
        Http::assertNothingSent();
    }

    public function test_the_whole_walk_works_on_the_frontends_form_and_never_visits_the_server(): void
    {
        $this->fakeSite();

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(0, $exit, $printed);
        foreach (self::STEPS as $step) {
            $this->assertStringContainsString('works   '.$step.':', $printed);
        }
        $this->assertStringContainsString('Signing in works on the development site.', $printed);
        $this->assertStringNotContainsString('FAILED', $printed);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::FRONTEND.'/sign-in/password'
            && $request->data() === ['_token' => 'formSecret', 'address' => SampleAdmin::ADDRESS, 'password' => SampleAdmin::PASSWORD]
            && $request->header('Cookie') === ['__Host-mhSession=one']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::FRONTEND.'/sign-out'
            && $request->data() === ['_token' => 'frontendSecret'] && $request->header('Cookie') === ['__Host-mhSession=two; __Host-mhBrowser=handle']);
        Http::assertNotSent(static fn (Request $request): bool => str_starts_with($request->url(), self::SERVER));
    }

    /**
     * Each step broken in turn, by the answer a broken site gives there.
     *
     * @return array<string, array{0: string, 1: int, 2: ?string, 3: string, 4: string}>
     */
    public static function brokenSteps(): array
    {
        return [
            'the frontend fails' => ['form', 500, null, self::STEPS[0], 'not the page with the password form'],
            'the password is refused' => ['password', 422, null, self::STEPS[1], 'the frontend did not finish the sign-in: it answered status 422'],
            'a second factor is asked' => ['password', 303, self::FRONTEND.'/sign-in/second-factor?step=signIn', self::STEPS[1], 'to '.self::FRONTEND.'/sign-in/second-factor, not a redirect to /portal'],
            'the portal asks for a sign-in' => ['portal', 302, self::FRONTEND.'/sign-in?returnTo=%2Fportal', self::STEPS[2], 'not the portal signed in'],
            'the sign-out is refused' => ['signOut', 419, null, self::STEPS[3], 'not a redirect to its home page'],
            'the server is not told' => ['signOut', 303, self::FRONTEND.'/sign-out/not-finished', self::STEPS[3], 'the server was not told of it'],
            'the sign-in goes on' => ['signOut', 302, self::FRONTEND, self::STEPS[3], 'so the sample admin is still signed in'],
        ];
    }

    #[DataProvider('brokenSteps')]
    public function test_a_broken_step_is_named_and_the_walk_stops_there(string $answer, int $status, ?string $location, string $step, string $why): void
    {
        $this->fakeSite([$answer => Http::response('', $status, $location === null ? [] : ['Location' => $location])]);

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAILED  '.$step.':', $printed);
        $this->assertStringContainsString($why, $printed);
        $this->assertStringContainsString('the step "'.$step.'" failed', $printed);
        $this->assertStringNotContainsString('works   '.$step.':', $printed);
        $after = array_slice(self::STEPS, (int) array_search($step, self::STEPS, true) + 1);
        foreach ($after as $later) {
            $this->assertStringNotContainsString($later.':', $printed);
        }
        $this->assertStringNotContainsString('Signing in works', $printed);
    }

    public function test_a_site_reached_by_an_address_is_said_in_one_line_and_walked_there_with_its_cookies_kept_together(): void
    {
        $server = 'https://198.51.100.2:8192';
        $frontend = 'https://198.51.100.2:8191';
        $this->fakeSite([], $server, $frontend);
        config(['app.url' => $server]);

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(0, $exit, $printed);
        $this->assertSame(1, substr_count($printed, 'The development site is reached from other machines (MH_DEV_ADDRESS is 198.51.100.2), and the sample admin\'s password is known to everyone.'));
        $this->assertStringContainsString('from '.$frontend.' to '.$server, $printed);
        $this->assertStringContainsString('Signing in works on the development site.', $printed);
        Http::assertSent(static fn (Request $request): bool => $request->url() === $frontend.'/sign-in?returnTo=%2Fportal');
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->url() === $frontend.'/sign-in/password'
            && $request->header('Cookie') === ['__Host-mhSession=one']);
    }

    public function test_a_site_reached_by_two_addresses_names_both_in_one_line_and_is_walked_at_each(): void
    {
        $server = 'https://198.51.100.2:8192';
        $first = 'https://198.51.100.2:8191';
        $second = 'https://203.0.113.4:8191';
        $this->fakeSite([], $server, $first, [$second]);
        config(['app.url' => $server, 'app.development.second_address' => '203.0.113.4']);

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(0, $exit, $printed);
        $this->assertSame(1, substr_count($printed, 'The development site is reached from other machines (MH_DEV_ADDRESS is 198.51.100.2 and MH_DEV_SECOND_ADDRESS is 203.0.113.4), and the sample admin\'s password is known to everyone.'));
        $this->assertSame(1, substr_count($printed, 'from '.$first.' to '.$server));
        $this->assertSame(1, substr_count($printed, 'from '.$second.' to '.$server), 'The server\'s address stays the first.');
        $this->assertSame(2, substr_count($printed, 'works   '.self::STEPS[3].':'));
        $this->assertStringContainsString('Signing in works on the development site, at both addresses.', $printed);
        foreach ([$first, $second] as $frontend) {
            Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->url() === $frontend.'/sign-in/password'
                && $request->header('Cookie') === ['__Host-mhSession=one']);
        }
        Http::assertNotSent(static fn (Request $request): bool => str_starts_with($request->url(), 'https://203.0.113.4:8192'));
    }

    public function test_a_broken_walk_at_the_second_address_names_it(): void
    {
        $server = 'https://198.51.100.2:8192';
        $second = 'https://203.0.113.4:8191';
        $this->fakeSite([], $server, 'https://198.51.100.2:8191');
        config(['app.url' => $server, 'app.development.second_address' => '203.0.113.4']);

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(1, $exit);
        $this->assertSame(4, substr_count($printed, 'works   '), 'The first address was walked whole.');
        $this->assertStringContainsString('Signing in does not work on the development site from '.$second.': the step "'.self::STEPS[0].'" failed.', $printed);
        $this->assertStringNotContainsString('Signing in works', $printed);
    }

    public function test_a_second_address_alone_is_said_plainly_and_the_walk_starts_at_the_frontends_name(): void
    {
        $this->fakeSite();
        config(['app.development.second_address' => '203.0.113.4']);

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(0, $exit, $printed);
        $this->assertSame(1, substr_count($printed, 'MH_DEV_SECOND_ADDRESS is 203.0.113.4, but it is used only beside MH_DEV_ADDRESS, which is not set, so the web server does not start: set MH_DEV_ADDRESS too, or take MH_DEV_SECOND_ADDRESS out.'));
        $this->assertStringNotContainsString('reached from other machines', $printed);
        $this->assertSame(1, substr_count($printed, 'Walking signing in'));
        $this->assertStringContainsString('from '.self::FRONTEND.' to '.self::SERVER, $printed);
    }

    public function test_a_loopback_address_is_said_to_be_unusable_for_signing_in_and_the_walk_starts_at_the_frontends_name(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        config(['app.url' => 'https://127.0.0.1:8192']);

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(1, $exit);
        $this->assertSame(1, substr_count($printed, 'MH_DEV_ADDRESS is 127.0.0.1, a loopback address, which cannot be used for signing in.'));
        $this->assertStringNotContainsString('reached from other machines', $printed);
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::FRONTEND.'/sign-in?returnTo=%2Fportal');
    }

    public function test_a_site_with_no_address_says_nothing_of_one(): void
    {
        $this->fakeSite();

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(0, $exit, $printed);
        $this->assertStringNotContainsString('MH_DEV_ADDRESS', $printed);
        $this->assertStringContainsString('from '.self::FRONTEND.' to '.self::SERVER, $printed);
    }

    public function test_a_site_that_cannot_be_reached_is_named_at_the_first_step(): void
    {
        $this->fakeSite(['form' => Create::rejectionFor(new ConnectException('Could not resolve host', new Psr7Request('GET', self::FRONTEND.'/sign-in')))]);

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAILED  '.self::STEPS[0].': the request could not be made', $printed);
    }

    /**
     * Answer as the development site does when signing in works, except where an answer is given.
     *
     * @param  array<string, PromiseInterface>  $broken  An answer by the name of the request it replaces:
     *                                                   form, password, portal or signOut.
     * @param  string  $server  The server's origin, which nothing is sent to.
     * @param  string  $frontend  The frontend's origin.
     * @param  list<string>  $otherFrontends  The frontend's origins at other addresses, answered the same.
     */
    private function fakeSite(array $broken = [], string $server = self::SERVER, string $frontend = self::FRONTEND, array $otherFrontends = []): void
    {
        $signedIn = false;
        $redirect = static fn (string $location, string $cookie = ''): PromiseInterface => Http::response('', 303, array_filter(['Location' => $location, 'Set-Cookie' => $cookie]));
        $origins = [$frontend, ...$otherFrontends];
        Http::fake(static function (Request $request) use (&$signedIn, $broken, $redirect, $origins): PromiseInterface {
            $url = $request->url();
            $frontend = $origins[0];
            foreach ($origins as $origin) {
                if (str_starts_with($url, $origin.'/') || $url === $origin) {
                    $frontend = $origin;
                }
            }
            $post = $request->method() === 'POST';
            $name = match (true) {
                str_starts_with($url, $frontend.'/sign-in?') => 'form',
                $post && $url === $frontend.'/sign-in/password' => 'password',
                $url === $frontend.'/portal' => 'portal',
                $post && $url === $frontend.'/sign-out' => 'signOut',
                default => 'unknown',
            };
            if (isset($broken[$name])) {
                return $broken[$name];
            }

            switch ($name) {
                case 'form':
                    return Http::response('<form method="post" action="'.$frontend.'/sign-in/password" data-testid="signInForm">'."\n".'<input type="hidden" name="_token" value="formSecret" autocomplete="off"></form>', 200, ['Set-Cookie' => '__Host-mhSession=one; path=/; secure; httponly']);
                case 'password':
                    $signedIn = true;

                    return $redirect($frontend.'/portal', '__Host-mhSession=two; path=/; secure; httponly');
                case 'portal':
                    return $signedIn
                        ? Http::response('<form method="post" action="'.$frontend.'/sign-out"><input type="hidden" name="_token" value="frontendSecret" autocomplete="off"></form>', 200, ['Set-Cookie' => '__Host-mhBrowser=handle; path=/; secure; httponly'])
                        : $redirect($frontend.'/sign-in?returnTo=%2Fportal');
                case 'signOut':
                    $signedIn = false;

                    return $redirect($frontend, '__Host-mhSession=three; path=/; secure; httponly');
                default:
                    return Http::response('', 404);
            }
        });
    }
}
