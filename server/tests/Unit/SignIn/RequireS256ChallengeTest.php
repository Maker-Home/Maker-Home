<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Http\Middleware\SignIn\RequireS256Challenge;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The authorization address's own check (docs/design.md API-14, API-24): every client uses PKCE with
 * S256, asks for the scope of everything and no other, and sends no prompt, or is refused in OAuth's
 * own words before Passport sees the request.
 */
final class RequireS256ChallengeTest extends TestCase
{
    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    public function test_an_s256_challenge_for_everything_goes_on_to_passport(): void
    {
        $response = $this->check(['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'scope' => 'everything']);

        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_no_challenge_is_refused(): void
    {
        $this->assertRefused('invalid_request', $this->check(['code_challenge_method' => 'S256', 'scope' => 'everything']));
        $this->assertRefused('invalid_request', $this->check(['code_challenge' => '', 'code_challenge_method' => 'S256', 'scope' => 'everything']));
    }

    public function test_a_challenge_made_another_way_is_refused(): void
    {
        $this->assertRefused('invalid_request', $this->check(['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'plain', 'scope' => 'everything']));
        $this->assertRefused('invalid_request', $this->check(['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 's256', 'scope' => 'everything']));
        $this->assertRefused('invalid_request', $this->check(['code_challenge' => self::CHALLENGE, 'scope' => 'everything']));
    }

    public function test_any_scope_but_everything_is_refused(): void
    {
        $this->assertRefused('invalid_scope', $this->check(['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'scope' => 'personalToken']));
        $this->assertRefused('invalid_scope', $this->check(['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'scope' => 'everything personalToken']));
        $this->assertRefused('invalid_scope', $this->check(['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256']));
    }

    public function test_a_request_with_a_prompt_is_refused(): void
    {
        foreach (['login', 'none', 'consent', ''] as $prompt) {
            $this->assertRefused('invalid_request', $this->check(['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'scope' => 'everything', 'prompt' => $prompt]));
        }
    }

    /**
     * Run the check on a request with a query.
     *
     * @param  array<string, string>  $query  The query.
     */
    private function check(array $query): Response
    {
        return (new RequireS256Challenge)->handle(Request::create('/oauth/authorize', 'GET', $query), static fn (Request $request): Response => new Response('', 204));
    }

    /**
     * Assert a refusal in OAuth's shape.
     *
     * @param  string  $error  OAuth's error code.
     * @param  Response  $response  The answer.
     */
    private function assertRefused(string $error, Response $response): void
    {
        $this->assertSame(400, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($body);
        $this->assertSame($error, $body['error'] ?? null);
        $this->assertIsString($body['error_description'] ?? null);
    }
}
