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

final class CheckSignInCommandTest extends TestCase
{
    private const string SERVER = 'https://server.localhost:8191';

    private const string FRONTEND = 'https://frontend.localhost:8191';

    /** The steps, in order, as the command names them. */
    private const array STEPS = [
        'The frontend\'s sign-in address',
        'The server\'s authorization address',
        'The sign-in page',
        'The password',
        'The return to the frontend with a code',
        'A signed-in page',
        'Signing out',
    ];

    private string $certificate = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->certificate = (string) tempnam(sys_get_temp_dir(), 'certificate');
        config(['app.url' => self::SERVER]);
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Local));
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
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment($environment));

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

    public function test_the_whole_round_trip_works_and_each_host_gets_only_its_own_cookies(): void
    {
        $this->fakeSite();

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(0, $exit, $printed);
        foreach (self::STEPS as $step) {
            $this->assertStringContainsString('works   '.$step.':', $printed);
        }
        $this->assertStringContainsString('Signing in works on the development site.', $printed);
        $this->assertStringNotContainsString('FAILED', $printed);
        $this->assertStringNotContainsString('theCode', $printed, 'The code is never printed.');
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::SERVER.'/signIn/password'
            && $request->data() === ['_token' => 'serverSecret', 'address' => SampleAdmin::ADDRESS, 'password' => SampleAdmin::PASSWORD]
            && $request->header('Cookie') === ['serverSession=one']);
        Http::assertSent(static fn (Request $request): bool => str_starts_with($request->url(), self::FRONTEND.'/signIn/return?')
            && $request->header('Cookie') === ['__Host-mhSession=one']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::FRONTEND.'/signOut'
            && $request->data() === ['_token' => 'frontendSecret'] && $request->header('Cookie') === ['__Host-mhSession=two']);
    }

    /**
     * Each step broken in turn, by the answer a broken site gives there.
     *
     * @return array<string, array{0: string, 1: int, 2: ?string, 3: string, 4: string}>
     */
    public static function brokenSteps(): array
    {
        return [
            'the frontend fails' => ['start', 500, null, self::STEPS[0], 'not a redirect to '.self::SERVER.'/oauth/authorize'],
            'the client is not registered' => ['authorize', 401, null, self::STEPS[1], 'Are the samples loaded'],
            'the page has no password form' => ['page', 200, null, self::STEPS[2], 'not the page with the password form'],
            'the password is refused' => ['password', 302, self::SERVER.'/signIn', self::STEPS[3], 'were not taken'],
            'the server sends back no code' => ['authorized', 302, self::FRONTEND.'/signIn/return?error=access_denied&state=theState', self::STEPS[4], 'with a code and a state'],
            'the frontend refuses the code' => ['return', 503, null, self::STEPS[5], 'did not finish the sign-in'],
            'the portal asks for a sign-in' => ['portal', 302, self::FRONTEND.'/signIn?returnTo=%2Fportal', self::STEPS[5], 'not the portal signed in'],
            'the sign-out is refused' => ['signOut', 419, null, self::STEPS[6], 'not a redirect to its home page'],
            'the server session goes on' => ['security', 200, null, self::STEPS[6], 'the sign-in session was not ended'],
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

    public function test_a_site_that_cannot_be_reached_is_named_at_the_first_step(): void
    {
        $this->fakeSite(['start' => Create::rejectionFor(new ConnectException('Could not resolve host', new Psr7Request('GET', self::FRONTEND.'/signIn')))]);

        [$exit, $printed] = $this->runCommand('mh:dev:check-sign-in', ['--certificate' => $this->certificate]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAILED  '.self::STEPS[0].': the request could not be made', $printed);
    }

    /**
     * Answer as the development site does when signing in works, except where an answer is given.
     *
     * @param  array<string, PromiseInterface>  $broken  An answer by the name of the request it replaces:
     *                                                   start, authorize, page, password, authorized, return,
     *                                                   portal, signOut or security.
     */
    private function fakeSite(array $broken = []): void
    {
        $signedIn = ['server' => false, 'frontend' => false];
        $redirect = static fn (string $location, string $cookie = ''): PromiseInterface => Http::response('', 302, array_filter(['Location' => $location, 'Set-Cookie' => $cookie]));
        Http::fake(static function (Request $request) use (&$signedIn, $broken, $redirect): PromiseInterface {
            $url = $request->url();
            $post = $request->method() === 'POST';
            $name = match (true) {
                str_starts_with($url, self::FRONTEND.'/signIn?') => 'start',
                str_starts_with($url, self::SERVER.'/oauth/authorize?') => $signedIn['server'] ? 'authorized' : 'authorize',
                $url === self::SERVER.'/signIn' => 'page',
                $post && $url === self::SERVER.'/signIn/password' => 'password',
                str_starts_with($url, self::FRONTEND.'/signIn/return?') => 'return',
                $url === self::FRONTEND.'/portal' => 'portal',
                $post && $url === self::FRONTEND.'/signOut' => 'signOut',
                $url === self::SERVER.'/signIn/security' => 'security',
                default => 'unknown',
            };
            if (isset($broken[$name])) {
                return $broken[$name];
            }

            switch ($name) {
                case 'start':
                    return $redirect(self::SERVER.'/oauth/authorize?client_id=theClient&state=theState', '__Host-mhSession=one; path=/; secure; httponly');
                case 'authorize':
                    return $redirect(self::SERVER.'/signIn', 'serverSession=one; path=/; secure; httponly');
                case 'page':
                    return Http::response('<form method="post" action="/signIn/password">'."\n".'<input type="hidden" name="_token" value="serverSecret"></form>');
                case 'password':
                    $signedIn['server'] = true;

                    return $redirect(self::SERVER.'/oauth/authorize?client_id=theClient&state=theState');
                case 'authorized':
                    return $redirect(self::FRONTEND.'/signIn/return?code=theCode&state=theState');
                case 'return':
                    $signedIn['frontend'] = true;

                    return $redirect('/portal', '__Host-mhSession=two; path=/; secure; httponly');
                case 'portal':
                    return $signedIn['frontend']
                        ? Http::response('<form method="post" action="'.self::FRONTEND.'/signOut"><input type="hidden" name="_token" value="frontendSecret" autocomplete="off"></form>')
                        : $redirect(self::FRONTEND.'/signIn?returnTo=%2Fportal');
                case 'signOut':
                    $signedIn = ['server' => false, 'frontend' => false];

                    return $redirect(self::FRONTEND, '__Host-mhSession=three; path=/; secure; httponly');
                case 'security':
                    return $signedIn['server'] ? Http::response('signed in') : $redirect(self::SERVER.'/signIn');
                default:
                    return Http::response('', 404);
            }
        });
    }
}
