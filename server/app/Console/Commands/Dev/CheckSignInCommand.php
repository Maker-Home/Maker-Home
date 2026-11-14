<?php

declare(strict_types=1);

namespace App\Console\Commands\Dev;

use App\Enums\EnvironmentName;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\DevelopmentSite;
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
 * `mh dev check-sign-in`: walks the sign-in round trip on the development site as the sample admin
 * ({@see SampleAdmin}), the way a browser does, and says whether each step worked. It is run after
 * `docker compose up -d` and `mh db install --load-samples` (or `mh db load-samples`), and it is
 * refused anywhere but a developer's machine.
 *
 * The steps: the frontend's sign-in address sends the browser to the server's authorization address,
 * which sends it to the sign-in page; the page shows the password form; the sample admin's address and
 * password are taken; the server sends the browser back to the frontend's return address with a code;
 * the frontend exchanges the code and shows the portal signed in; and the frontend signs the sample
 * admin out, after which the portal asks for a sign-in again. It stops at the first step that fails
 * and names it. The addresses are the ones in use on the development site, each app on its own port:
 * the server's from its own configuration, the frontend's at the address the site is reached by where a
 * sign-in can return to it and at frontend.localhost otherwise, as the sample data registers it
 * ({@see DevelopmentSite::frontendOrigin()}). Each browser cookie is kept for its own host, as a browser
 * keeps it, so at an address the two apps' cookies are kept together, as a browser keeps them for one
 * host whatever the port. Where an address is set it says first, in one line, that the site is reached
 * from other machines, or that a loopback address cannot be used for signing in, and walks the trip all
 * the same.
 *
 * It changes what a sign-in changes and nothing else: a sign-in session for the sample admin, which
 * the sign-out at the end ends, and the counts the rate limits keep. A run that stops after the
 * password and before the sign-out leaves that sign-in session to end as an idle one does.
 *
 * Where it runs. Run through `mh`, it runs in the server's container, where an HTTP library answers
 * `server.localhost` and `frontend.localhost` with the container itself. So where the web server's
 * service name `mh-web` resolves, each request goes to that service on the same port, still addressed
 * as a browser addresses it: the same host name and port in the request, in the name the certificate is
 * checked against and in the cookies. Elsewhere (a host whose PHP runs the server, where the ports are
 * published) the requests go where they are addressed. The certificate is checked against the
 * development certificate itself, `dev/certificates/development.crt` unless `--certificate` names
 * another, and is never left unchecked. What this
 * proves: the site's configuration, the web server's routing of the two ports, the frontend's and the
 * server's sign-in code, the registered client and the sample admin, as seen from inside the stack.
 * What it cannot prove: what a browser on the host sees, whether the host trusts the certificate or
 * reaches the published ports, and anything a script on the pages does.
 *
 *     mh dev check-sign-in
 */
#[Signature('mh:dev:check-sign-in
    {--certificate=dev/certificates/development.crt : The certificate the web server presents, from the checkout\'s root or as a full path}')]
#[Description('Walk the sign-in round trip on the development site as the sample admin, and say whether each step worked')]
final class CheckSignInCommand extends Command
{
    /** The web server's service name inside the stack, where each HTTPS port is the one the host publishes. */
    public const string WEB_SERVICE = 'mh-web';

    /** The frontend page the sign-in returns to, and the page that shows a person signed in. */
    public const string PORTAL = '/portal';

    /** The server's page that shows a person signed in at the sign-in pages, and sends anyone else to sign in. */
    public const string SECURITY_PAGE = '/signIn/security';

    /** How long one request may take, in seconds. */
    private const int TIMEOUT_SECONDS = 15;

    /** How many redirects within the server the return to the frontend may take. */
    private const int SERVER_HOPS = 4;

    /** @var array<string, array<string, string>> Each host's cookies, by name, as a browser keeps them. */
    private array $cookies = [];

    /** @var array<string, mixed> The HTTP client's options for every request. */
    private array $options = [];

    /**
     * Walk the round trip.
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
        $serverAddress = $config->get('app.url');
        $server = self::origin(is_string($serverAddress) ? $serverAddress : '');
        $frontend = self::origin($site->frontendOrigin());
        if ($server === null || $frontend === null) {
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
        $notice = $site->notice();
        if ($notice !== null) {
            $this->warn($notice);
        }
        $this->cookies = [];
        $through = gethostbynamel(self::WEB_SERVICE) !== false;
        $this->options = self::clientOptions($certificate, $through ? [$server, $frontend] : []);
        $this->line('Walking the sign-in round trip as the sample admin ('.SampleAdmin::ADDRESS.') from '.$frontend['origin'].' to '.$server['origin'].', '
            .($through ? 'through the web server\'s service '.self::WEB_SERVICE.' on the same ports.' : 'to the addresses as they are.'));

        $failed = $this->walk($http, $server['origin'], $frontend['origin']);
        if ($failed !== null) {
            $this->error("Signing in does not work on the development site: the step \"{$failed}\" failed.");

            return self::FAILURE;
        }
        $this->info('Signing in works on the development site.');

        return self::SUCCESS;
    }

    /**
     * The steps, in order, stopping at the first that fails.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  string  $server  The server's origin, such as `https://server.localhost:8192`.
     * @param  string  $frontend  The frontend's origin.
     * @return ?string The name of the step that failed, or null when every step worked.
     */
    private function walk(Factory $http, string $server, string $frontend): ?string
    {
        try {
            $step = 'The frontend\'s sign-in address';
            $start = $this->send($http, 'GET', $frontend.'/signIn?returnTo='.rawurlencode(self::PORTAL));
            $authorize = $this->redirectTo($start, $frontend);
            if ($authorize === null || ! str_starts_with($authorize, $server.'/oauth/authorize?')) {
                return $this->failed($step, $frontend.'/signIn answered '.$this->described($start, $frontend).', not a redirect to '.$server.'/oauth/authorize.');
            }
            $this->passed($step, 'sent the browser to the server\'s authorization address.');

            $step = 'The server\'s authorization address';
            $toPage = $this->redirectTo($this->send($http, 'GET', $authorize), $server);
            if ($toPage !== $server.'/signIn') {
                $why = $toPage === null ? 'did not redirect' : 'redirected to '.$toPage;

                return $this->failed($step, "it {$why}, not to {$server}/signIn. Are the samples loaded (mh db load-samples), and the token signing pair in place (mh signIn make-signing-key, then docker compose restart mh-server)?");
            }
            $this->passed($step, 'sent the browser to the sign-in page.');

            $step = 'The sign-in page';
            $page = $this->send($http, 'GET', $toPage);
            $secret = $page->status() === 200 ? self::formSecret($page->body(), '/signIn/password') : null;
            if ($secret === null) {
                return $this->failed($step, "{$toPage} answered ".$this->described($page, $server).', not the page with the password form.');
            }
            $this->passed($step, 'shown, with the password form.');

            $step = 'The password';
            $afterPassword = $this->send($http, 'POST', $server.'/signIn/password', ['_token' => $secret, 'address' => SampleAdmin::ADDRESS, 'password' => SampleAdmin::PASSWORD]);
            $next = $this->redirectTo($afterPassword, $server);
            if ($next === null || str_starts_with($next, $server.'/signIn')) {
                return $this->failed($step, 'the sample admin\'s address and password were not taken: the server answered '.$this->described($afterPassword, $server).'. Are the samples loaded (mh db load-samples)?');
            }
            $this->passed($step, 'taken.');

            $step = 'The return to the frontend with a code';
            for ($hop = 0; $hop < self::SERVER_HOPS && $next !== null && str_starts_with($next, $server.'/'); $hop++) {
                $answer = $this->send($http, 'GET', $next);
                $next = $this->redirectTo($answer, $server);
            }
            $return = $next === null ? null : parse_url($next);
            parse_str(is_array($return) ? $return['query'] ?? '' : '', $query);
            if ($next === null || ! str_starts_with($next, $frontend.'/signIn/return?') || ! is_string($query['code'] ?? null) || ! is_string($query['state'] ?? null)) {
                return $this->failed($step, 'the server did not send the browser to '.$frontend.'/signIn/return with a code and a state'.($next === null ? '' : ': it sent it to '.self::withoutQuery($next)).'.');
            }
            $this->passed($step, 'the server sent the browser to '.$frontend.'/signIn/return with a code.');

            $step = 'A signed-in page';
            $completed = $this->send($http, 'GET', $next);
            $landing = $this->redirectTo($completed, $frontend);
            if ($landing !== $frontend.self::PORTAL) {
                return $this->failed($step, 'the frontend did not finish the sign-in: it answered '.$this->described($completed, $frontend).', not a redirect to '.self::PORTAL.'.');
            }
            $portal = $this->send($http, 'GET', $landing);
            $signOutSecret = $portal->status() === 200 ? self::formSecret($portal->body(), $frontend.'/signOut') : null;
            if ($signOutSecret === null) {
                return $this->failed($step, self::PORTAL.' answered '.$this->described($portal, $frontend).', not the portal signed in.');
            }
            $this->passed($step, 'the frontend exchanged the code and showed the portal signed in.');

            $step = 'Signing out';
            $signOut = $this->send($http, 'POST', $frontend.'/signOut', ['_token' => $signOutSecret]);
            if (! in_array($this->redirectTo($signOut, $frontend), [$frontend, $frontend.'/'], true)) {
                return $this->failed($step, 'the frontend answered the sign-out with '.$this->described($signOut, $frontend).', not a redirect to its home page.');
            }
            $after = $this->redirectTo($this->send($http, 'GET', $frontend.self::PORTAL), $frontend);
            if ($after === null || ! str_starts_with($after, $frontend.'/signIn?')) {
                return $this->failed($step, 'after the sign-out '.self::PORTAL.' '.($after === null ? 'did not ask for a sign-in' : 'redirected to '.self::withoutQuery($after)).', so the sample admin is still signed in.');
            }
            $security = $this->redirectTo($this->send($http, 'GET', $server.self::SECURITY_PAGE), $server);
            if ($security === null || ! str_starts_with($security, $server.'/signIn')) {
                return $this->failed($step, 'the frontend signed out, but the server\'s '.self::SECURITY_PAGE.' page still shows the sample admin signed in: the sign-in session was not ended.');
            }
            $this->passed($step, 'the frontend signed the sample admin out, and the portal and the server\'s sign-in pages ask for a sign-in again.');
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
     * @param  string  $address  The full address.
     * @param  array<string, string>  $form  The form's fields, for a POST.
     *
     * @throws HttpClientException When the request cannot be made at all.
     */
    private function send(Factory $http, string $method, string $address, array $form = []): Response
    {
        $host = self::hostOf($address);
        $cookies = $this->cookies[$host] ?? [];
        $request = $http->withOptions($this->options)->withoutRedirecting()->timeout(self::TIMEOUT_SECONDS)->withHeaders(array_filter([
            'Accept' => 'text/html',
            'Cookie' => implode('; ', array_map(static fn (string $name, string $value): string => $name.'='.$value, array_keys($cookies), $cookies)),
        ], static fn (string $value): bool => $value !== ''));
        $response = $method === 'POST' ? $request->asForm()->post($address, $form) : $request->get($address);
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
     * @param  string  $address  The address.
     * @return ?array{origin: string, host: string, port: int} Null when it is not an https address with a host.
     */
    private static function origin(string $address): ?array
    {
        $parts = parse_url($address);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return null;
        }
        $port = $parts['port'] ?? 443;

        return ['origin' => 'https://'.$parts['host'].($port === 443 ? '' : ':'.$port), 'host' => $parts['host'], 'port' => $port];
    }

    /**
     * The host an address names, which its cookies are kept under.
     *
     * @param  string  $address  The full address.
     */
    private static function hostOf(string $address): string
    {
        $host = parse_url($address, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /**
     * An address without its query, which can carry a code or a state that is not printed.
     *
     * @param  string  $address  The address.
     */
    private static function withoutQuery(string $address): string
    {
        return explode('?', $address, 2)[0];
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
