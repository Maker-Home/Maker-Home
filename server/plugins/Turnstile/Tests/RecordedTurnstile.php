<?php

declare(strict_types=1);

namespace Plugins\Turnstile\Tests;

use App\Contracts\Capabilities\Challenge;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\Turnstile\TurnstileApi;

/**
 * Cloudflare Turnstile, faked in Laravel's HTTP client as its pages on client-side rendering and server-side
 * validation document it.
 *
 * A widget drawn with a challenge's site key, action and custom data gives a token ({@see solve()}), and the
 * check of a token, a form posted to the siteverify address, is answered with JSON holding `success` and
 * `error-codes`, and, for a token that passes, `challenge_ts`, `hostname`, `action` and `cdata` as the widget
 * was drawn with them. A secret key it did not issue is `invalid-input-secret`; a token it never gave is
 * `invalid-input-response`; a token checked once already is `timeout-or-duplicate`. Which HTTP status comes
 * with a refusal is to confirm; 200 is recorded. Every request is kept, and nothing leaves the process.
 */
final class RecordedTurnstile
{
    /** The widget's site key. */
    public const string SITE_KEY = '0x4AAAAAAAsiteKeyOfTheWidget';

    /** The widget's secret key, which a test looks for where it must not be. */
    public const string SECRET_KEY = '0x4AAAAAAAsEcReTkEyOfTheWidget0123456789';

    /** The host name the widget was drawn on. */
    public const string HOSTNAME = 'frontend.example.org';

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** @var ?int The status every check is answered with an HTML page of, where one is set. */
    public ?int $failing = null;

    /** @var ?string The error code every check is refused with, where one is set. */
    public ?string $refusing = null;

    /** Whether every check fails to connect. */
    public bool $unreachable = false;

    /** Whether a token that passes is answered without `challenge_ts`, which the documentation always gives. */
    public bool $withoutSolvedTime = false;

    /** @var array<string, array{action: string, cdata: string, solvedAt: int}> The tokens the widget gave, by token, with what it was drawn with. */
    private array $given = [];

    /** @var array<string, true> The tokens checked once already. */
    private array $checked = [];

    /** How many tokens the widget gave. */
    private int $solved = 0;

    /**
     * Fake the client.
     *
     * @param  int  $now  When a widget is solved, in seconds since the epoch.
     */
    public function __construct(public int $now = 1_800_000_000)
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): mixed => $this->respond($request));
    }

    /**
     * Solve the widget a page drew for a challenge, as a person at the page would, and give its token.
     *
     * @param  Challenge  $challenge  The challenge the widget was drawn for.
     * @param  ?string  $action  The action it was drawn with, where a page drew another.
     * @param  ?string  $cData  The custom data it was drawn with, where a page drew other.
     */
    public function solve(Challenge $challenge, ?string $action = null, ?string $cData = null): string
    {
        $this->solved++;
        $token = '0.tOkEn'.str_pad((string) $this->solved, 6, '0', STR_PAD_LEFT).'.'.str_repeat('Ab9_-', 60);
        $this->given[$token] = [
            'action' => $action ?? $challenge->parameters['action'],
            'cdata' => $cData ?? $challenge->parameters['cData'],
            'solvedAt' => $this->now,
        ];

        return $token;
    }

    /**
     * Every request made, in order.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        return array_values(array_map(static fn (array $pair): Request => $pair[0], $this->http->recorded()->all()));
    }

    /**
     * The answer to one request, as the documentation gives it.
     *
     * @param  Request  $request  The request.
     */
    private function respond(Request $request): mixed
    {
        if ($this->unreachable) {
            return Factory::failedConnection('Could not resolve host: challenges.cloudflare.com')($request);
        }
        if ($this->failing !== null) {
            return Factory::response('<html>Bad gateway</html>', $this->failing, ['Content-Type' => 'text/html']);
        }
        if ($request->method() !== 'POST' || $request->url() !== TurnstileApi::VERIFY_URL || ! $request->isForm()) {
            return Factory::response('Not found', 404);
        }
        $data = $request->data();
        if ($this->refusing !== null) {
            return self::refused($this->refusing);
        }
        if (($data['secret'] ?? '') === '') {
            return self::refused('missing-input-secret');
        }
        if ($data['secret'] !== self::SECRET_KEY) {
            return self::refused('invalid-input-secret');
        }
        $token = $data['response'] ?? '';
        if ($token === '') {
            return self::refused('missing-input-response');
        }
        $given = $this->given[$token] ?? null;
        if ($given === null) {
            return self::refused('invalid-input-response');
        }
        if (isset($this->checked[$token]) || $this->now - $given['solvedAt'] > 300) {
            return self::refused('timeout-or-duplicate');
        }
        $this->checked[$token] = true;

        $passed = [
            'success' => true,
            'challenge_ts' => gmdate('Y-m-d\TH:i:s.000\Z', $given['solvedAt']),
            'hostname' => self::HOSTNAME,
            'error-codes' => [],
            'action' => $given['action'],
            'cdata' => $given['cdata'],
        ];
        if ($this->withoutSolvedTime) {
            unset($passed['challenge_ts']);
        }

        return Factory::response((string) json_encode($passed), 200, ['Content-Type' => 'application/json']);
    }

    /**
     * A check that did not pass, as the documentation gives it.
     *
     * @param  string  $code  Cloudflare's error code.
     */
    private static function refused(string $code): mixed
    {
        return Factory::response((string) json_encode(['success' => false, 'error-codes' => [$code]]), 200, ['Content-Type' => 'application/json']);
    }
}
