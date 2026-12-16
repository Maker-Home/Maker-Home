<?php

declare(strict_types=1);

namespace App\Console\Commands\Dev;

use App\Enums\EnvironmentName;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\DevelopmentSite;
use App\Support\FrontendPaths;
use App\Support\SignInPages\SampleAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;

/**
 * `mh dev check-sign-in`: walks signing in on the development site as the sample admin
 * ({@see SampleAdmin}), the way a browser does, on the frontend's own sign-in form, and says whether each
 * step worked. It is run after `docker compose up -d` and `mh db install --load-samples` (or
 * `mh db load-samples`), and it is refused anywhere but a developer's machine.
 *
 * The steps: the frontend's sign-in page shows its form; the sample admin's address and password are
 * typed into it, which the frontend passes on to the server's first-party operations under its own key,
 * is given the one-time code and exchanges it, and sends the browser on to the portal; the portal shows
 * the sample admin signed in; and the frontend signs the sample admin out, after which the portal asks
 * for a sign-in again, with no sign-in finished silently from the browser's handle. The browser never
 * visits the server's own address. It stops at the first step that fails and names it. The frontend's
 * address is the one in use on the development site, at the address the site is reached by where a
 * sign-in can be finished there and at frontend.localhost otherwise, as the sample data registers it
 * ({@see DevelopmentSite::frontendOrigin()}); the server's is printed with it. Where a second address is
 * published and a sign-in can be finished there, the whole walk is made again from the frontend at that
 * address, with the server's address the same ({@see DevelopmentSite::frontendOrigins()}). Each browser
 * cookie is kept for its own host, as a browser keeps it, and no walk keeps another's. Where an address is
 * set it says first, in one line, that the site is reached from other machines, naming each address, and
 * in a line each, that a loopback address cannot be used for signing in or that the second address
 * cannot be used as it is given, and walks it all the same ({@see DevelopmentSite::notices()}).
 *
 * It changes what a sign-in changes and nothing else: a sign-in session for the sample admin, which
 * the sign-out at the end ends, and the counts the rate limits keep. A run that stops after the
 * password and before the sign-out leaves that sign-in session to end as an idle one does.
 *
 * Where it runs. Run through `mh`, it runs in the server's container, where an HTTP library answers
 * `frontend.localhost` with the container itself. So where the web server's
 * service name `mh-web` resolves, each request goes to that service on the same port, still addressed
 * as a browser addresses it: the same host name and port in the request, in the name the certificate is
 * checked against and in the cookies. Elsewhere (a host whose PHP runs the server, where the ports are
 * published) the requests go where they are addressed. The certificate is checked against the
 * development certificate itself, `dev/certificates/development.crt` unless `--certificate` names
 * another, and is never left unchecked. What this proves: the site's configuration, the web server's
 * routing to the frontend and the frontend's to the API, the frontend's and the server's sign-in code,
 * the frontend's key and its mark, the registered client and the sample admin, as seen from inside the
 * stack.
 * What it cannot prove: what a browser on the host sees, whether the host trusts the certificate or
 * reaches the published ports, and anything a script on the pages does.
 *
 *     mh dev check-sign-in
 */
#[Signature('mh:dev:check-sign-in
    {--certificate=dev/certificates/development.crt : The certificate the web server presents, from the checkout\'s root or as a full path}')]
#[Description('Walk signing in on the development site\'s own form as the sample admin, and say whether each step worked')]
final class CheckSignInCommand extends Command
{
    /** The web server's service name inside the stack, where each HTTPS port is the one the host publishes. */
    public const string WEB_SERVICE = 'mh-web';

    /** The frontend page the sign-in returns to, and the page that shows a person signed in. */
    public const string PORTAL = FrontendPaths::PORTAL;

    /** Where the frontend's form sends a password. */
    public const string PASSWORD_FORM = FrontendPaths::SIGN_IN_PASSWORD;

    /** How long one request may take, in seconds. */
    private const int TIMEOUT_SECONDS = 15;

    /** @var array<string, array<string, string>> Each host's cookies, by name, as a browser keeps them. */
    private array $cookies = [];

    /** @var array<string, mixed> The HTTP client's options for every request. */
    private array $options = [];

    /**
     * Walk signing in.
     *
     * @param  RuntimeEnvironment  $environment  Where this runs: a developer's machine only.
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  Repository  $config  The server's own address.
     * @param  Application  $app  Where the checkout is, for the certificate.
     * @param  DevelopmentSite  $site  The frontend's address in use, and the address the site is reached by.
     */
    public function handle(RuntimeEnvironment $environment, Factory $http, Repository $config, Application $app, DevelopmentSite $site): int
    {
        if ($environment->name !== EnvironmentName::Local) {
            $this->error("mh dev check-sign-in walks the development site and is refused outside a developer's machine ({$environment->name->value}). Nothing was sent.");

            return self::FAILURE;
        }
        $serverUrl = $config->get('app.url');
        $server = self::origin(is_string($serverUrl) ? $serverUrl : '');
        $frontends = array_values(array_filter(array_map(self::origin(...), $site->frontendOrigins())));
        if ($server === null || $frontends === []) {
            $this->error('The server\'s address (MH_SERVER_URL) is not an https address.');

            return self::FAILURE;
        }
        $given = $this->option('certificate');
        $given = is_string($given) ? $given : '';
        $certificate = str_starts_with($given, '/') ? $given : dirname($app->basePath()).'/'.$given;
        if (! is_file($certificate)) {
            $this->error("There is no certificate at {$given}: the web server makes the development certificate when it starts (docker compose up -d).");

            return self::FAILURE;
        }
        foreach ($site->notices() as $notice) {
            $this->warn($notice);
        }
        $through = gethostbynamel(self::WEB_SERVICE) !== false;
        $this->options = self::clientOptions($certificate, $through ? $frontends : []);
        foreach ($frontends as $frontend) {
            $this->cookies = [];
            $this->line('Walking signing in on the frontend\'s own form as the sample admin ('.SampleAdmin::ADDRESS.') from '.$frontend['origin'].' to '.$server['origin'].', '
                .($through ? 'through the web server\'s service '.self::WEB_SERVICE.' on the same ports.' : 'to the addresses as they are.'));

            $failed = $this->walk($http, $server['origin'], $frontend['origin']);
            if ($failed !== null) {
                $this->error("Signing in does not work on the development site from {$frontend['origin']}: the step \"{$failed}\" failed.");

                return self::FAILURE;
            }
        }
        $this->info(count($frontends) === 1 ? 'Signing in works on the development site.' : 'Signing in works on the development site, at both addresses.');

        return self::SUCCESS;
    }

    /**
     * The steps, in order, stopping at the first that fails.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  string  $server  The server's origin, such as `https://server.localhost:8192`, which the
     *                          browser never visits.
     * @param  string  $frontend  The frontend's origin.
     * @return ?string The name of the step that failed, or null when every step worked.
     */
    private function walk(Factory $http, string $server, string $frontend): ?string
    {
        try {
            $step = 'The frontend\'s sign-in form';
            $form = $this->send($http, 'GET', $frontend.FrontendPaths::SIGN_IN.'?returnTo='.rawurlencode(self::PORTAL));
            $secret = $form->status() === 200 ? self::formSecret($form->body(), $frontend.self::PASSWORD_FORM) : null;
            if ($secret === null) {
                return $this->failed($step, $frontend.FrontendPaths::SIGN_IN.' answered '.$this->described($form, $frontend).', not the page with the password form.');
            }
            $this->passed($step, 'shown, with the password form.');

            $step = 'The password';
            $afterPassword = $this->send($http, 'POST', $frontend.self::PASSWORD_FORM, ['_token' => $secret, 'address' => SampleAdmin::ADDRESS, 'password' => SampleAdmin::PASSWORD]);
            $landing = $this->redirectTo($afterPassword, $frontend);
            if ($landing !== $frontend.self::PORTAL) {
                return $this->failed($step, 'the frontend did not finish the sign-in: it answered '.$this->described($afterPassword, $frontend).', not a redirect to '.self::PORTAL.'. '
                    .'Are the samples loaded (mh db load-samples), with the development frontend\'s key that passes sign-ins on, and the token signing pair in place on '.$server.' (mh signIn make-signing-key, then docker compose restart mh-server)?');
            }
            $this->passed($step, 'taken: the frontend passed it on to the server, exchanged the code and sent the browser to '.self::PORTAL.'.');

            $step = 'A signed-in page';
            $portal = $this->send($http, 'GET', $landing);
            $signOutSecret = $portal->status() === 200 ? self::formSecret($portal->body(), $frontend.FrontendPaths::SIGN_OUT) : null;
            if ($signOutSecret === null) {
                return $this->failed($step, self::PORTAL.' answered '.$this->described($portal, $frontend).', not the portal signed in.');
            }
            $this->passed($step, 'the portal shows the sample admin signed in.');

            $step = 'Signing out';
            $signOut = $this->send($http, 'POST', $frontend.FrontendPaths::SIGN_OUT, ['_token' => $signOutSecret]);
            if (! in_array($this->redirectTo($signOut, $frontend), [$frontend, $frontend.'/'], true)) {
                return $this->failed($step, 'the frontend answered the sign-out with '.$this->described($signOut, $frontend).', not a redirect to its home page: the server was not told of it.');
            }
            $after = $this->redirectTo($this->send($http, 'GET', $frontend.self::PORTAL), $frontend);
            if ($after === null || ! str_starts_with($after, $frontend.FrontendPaths::SIGN_IN.'?')) {
                return $this->failed($step, 'after the sign-out '.self::PORTAL.' '.($after === null ? 'did not ask for a sign-in' : 'redirected to '.self::withoutQuery($after)).', so the sample admin is still signed in.');
            }
            $this->passed($step, 'the frontend signed the sample admin out at the server, and the portal asks for a sign-in again.');
        } catch (HttpClientException $failure) {
            return $this->failed($step, 'the request could not be made: '.$failure->getMessage());
        }

        return null;
    }

    /**
     * Make one request as the browser would, with the cookies kept for its host, and keep the ones the
     * answer sets. Redirects are not followed: each one is a step to look at.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  string  $method  GET or POST.
     * @param  string  $url  The full address.
     * @param  array<string, string>  $form  The form's fields, for a POST.
     *
     * @throws HttpClientException When the request cannot be made at all.
     */
    private function send(Factory $http, string $method, string $url, array $form = []): Response
    {
        $host = self::hostOf($url);
        $cookies = $this->cookies[$host] ?? [];
        $request = $http->withOptions($this->options)->withoutRedirecting()->timeout(self::TIMEOUT_SECONDS)->withHeaders(array_filter([
            'Accept' => 'text/html',
            'Cookie' => implode('; ', array_map(static fn (string $name, string $value): string => $name.'='.$value, array_keys($cookies), $cookies)),
        ], static fn (string $value): bool => $value !== ''));
        $response = $method === 'POST' ? $request->asForm()->post($url, $form) : $request->get($url);
        foreach ($response->headers()['Set-Cookie'] ?? [] as $setCookie) {
            $pair = explode(';', $setCookie, 2)[0];
            if (str_contains($pair, '=')) {
                [$name, $value] = explode('=', $pair, 2);
                $this->cookies[$host][trim($name)] = trim($value);
            }
        }

        return $response;
    }

    /**
     * Where an answer redirects to, as a full address: a path is taken on the origin that answered.
     *
     * @param  Response  $response  The answer.
     * @param  string  $origin  The origin that answered.
     * @return ?string Null when the answer is not a redirect.
     */
    private function redirectTo(Response $response, string $origin): ?string
    {
        $location = $response->header('Location');
        if (! $response->redirect() || $location === '') {
            return null;
        }

        return str_starts_with($location, '/') && ! str_starts_with($location, '//') ? $origin.$location : $location;
    }

    /**
     * Print a step that worked.
     *
     * @param  string  $step  The step.
     * @param  string  $what  What it did.
     */
    private function passed(string $step, string $what): void
    {
        $this->line("  works   {$step}: {$what}");
    }

    /**
     * Print a step that failed.
     *
     * @param  string  $step  The step.
     * @param  string  $why  What went wrong.
     * @return string The step, for the summary.
     */
    private function failed(string $step, string $why): string
    {
        $this->line("  FAILED  {$step}: {$why}");

        return $step;
    }

    /**
     * An answer as a person reads it: its status, and where it redirects.
     *
     * @param  Response  $response  The answer.
     * @param  string  $origin  The origin that answered.
     */
    private function described(Response $response, string $origin): string
    {
        $to = $this->redirectTo($response, $origin);

        return 'status '.$response->status().($to === null ? '' : ' to '.self::withoutQuery($to));
    }

    /**
     * The secret in a form's `_token` field, read from the first form sent to an address.
     *
     * @param  string  $html  The page.
     * @param  string  $action  The form's action, as the page writes it.
     * @return ?string Null when the page has no such form with a secret.
     */
    private static function formSecret(string $html, string $action): ?string
    {
        $pattern = '#<form\b[^>]*\baction="'.preg_quote(htmlspecialchars($action), '#').'"[^>]*>.*?<input\b[^>]*\bname="_token"[^>]*\bvalue="([^"]+)"#s';

        return preg_match($pattern, $html, $match) === 1 ? html_entity_decode($match[1]) : null;
    }

    /**
     * An address's origin, its host and its port, when it is an https address.
     *
     * @param  string  $url  The address.
     * @return ?array{origin: string, host: string, port: int} Null when it is not an https address with a host.
     */
    private static function origin(string $url): ?array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return null;
        }
        $port = $parts['port'] ?? 443;

        return ['origin' => 'https://'.$parts['host'].($port === 443 ? '' : ':'.$port), 'host' => $parts['host'], 'port' => $port];
    }

    /**
     * The host an address names, which its cookies are kept under.
     *
     * @param  string  $url  The full address.
     */
    private static function hostOf(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /**
     * An address without its query, which is not printed.
     *
     * @param  string  $url  The address.
     */
    private static function withoutQuery(string $url): string
    {
        return explode('?', $url, 2)[0];
    }

    /**
     * The HTTP client's options: the development certificate as the one authority trusted, and, inside
     * the stack, each origin's connection made to the web server's service on the origin's own port.
     *
     * @param  string  $certificate  The development certificate's path.
     * @param  list<array{origin: string, host: string, port: int}>  $through  The origins to connect to the web server's service.
     * @return array<string, mixed>
     */
    private static function clientOptions(string $certificate, array $through): array
    {
        $connectTo = array_map(static fn (array $origin): string => $origin['host'].':'.$origin['port'].':'.self::WEB_SERVICE.':'.$origin['port'], $through);

        return [
            'verify' => $certificate,
            'protocols' => ['https'],
            'connect_timeout' => self::TIMEOUT_SECONDS,
            'curl' => $connectTo === [] ? [] : [CURLOPT_CONNECT_TO => $connectTo],
        ];
    }
}
