<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Services\SignIn\SigningKeys;
use App\Support\Secrets\Keyring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\PersonalAccessTokenFactory;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * The key pair that signs people's tokens (docs/design.md API-15, SEC-29, SEC-64): replaced in one step,
 * after which every token and personal token issued before stops at once while sign-in sessions go on
 * and a client renews; the private half is never in a log line, an audit entry or an answer; with no
 * sealed pair nothing is signed or checked, and the library's own commands, its key file's among them,
 * are not offered.
 */
final class SigningKeysTest extends SignInTestCase
{
    public function test_replacing_the_pair_stops_every_old_token_and_a_client_renews_and_carries_on(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();

        [$code, $printed] = $this->runCommand('mh:signIn:make-signing-key', ['--replace' => true]);
        $this->restartServer();

        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('PRIVATE KEY', $printed);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
        $renewed = $this->tokenAddress([
            'grant_type' => 'refresh_token',
            'client_id' => $signedIn['client']->public_id,
            'client_secret' => $signedIn['secret'],
            'refresh_token' => $signedIn['refreshToken'],
        ]);
        $renewed->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$renewed->json('access_token')])
            ->assertStatus(200)->assertJsonPath('signInSessionId', $signedIn['session']->public_id);
    }

    public function test_making_the_pair_again_without_replace_changes_nothing(): void
    {
        $keys = $this->app->make(SigningKeys::class);
        $before = $keys->load();

        [$code, $printed] = $this->runCommand('mh:signIn:make-signing-key');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('in place already', $printed);
        $this->assertSame($before?->publicKey, $keys->load()?->publicKey);
    }

    public function test_the_private_half_is_in_no_log_line_audit_entry_or_answer(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $private = (string) $this->app->make(SigningKeys::class)->load()?->privateKey;
        $marker = substr((string) preg_replace('/-----[^-]+-----|\s/', '', $private), 40, 48);
        $answers = [];

        $signedIn = $this->callers->signedIn();
        $answers[] = $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->getContent();
        $answers[] = $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.Str::random(80)])->getContent();
        $answers[] = $this->tokenAddress(['grant_type' => 'refresh_token', 'client_id' => $signedIn['client']->public_id, 'client_secret' => 'wrong', 'refresh_token' => $signedIn['refreshToken']])->getContent();
        $answers[] = $this->callOperation('POST', '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens', ['name' => 'Script'], $signedIn['headers'])->getContent();
        $answers[] = print_r($this->app->make(SigningKeys::class)->load(), true);

        $this->assertNotSame('', $marker);
        $this->assertStringNotContainsString($marker, json_encode($log->entries(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($marker, json_encode([DB::table('audit_entries')->get(), DB::table('audit_sensitive_values')->get(), DB::table('settings')->get()], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($marker, implode("\n", array_map('strval', $answers)));
        $this->assertSame([], $log->messages('error'), 'A token refused is an expected answer, not an error.');
    }

    public function test_with_no_sealed_pair_no_token_can_be_signed_or_checked(): void
    {
        $folder = sys_get_temp_dir().'/mh-no-pair-'.bin2hex(random_bytes(6));
        $this->app->instance(SigningKeys::class, new SigningKeys($this->app->make(Keyring::class), $folder.'/pair'));
        $this->restartServer();

        foreach ([AuthorizationServer::class, ResourceServer::class, PersonalAccessTokenFactory::class] as $needsKeys) {
            try {
                $this->app->make($needsKeys);
                $this->fail($needsKeys.' was made with no sealed pair in place.');
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString('No sealed signing pair', $refused->getMessage());
            }
        }
        $this->assertNull($this->app->make('config')->get('passport.private_key'));
        $this->assertDirectoryDoesNotExist($folder);
    }

    public function test_none_of_the_librarys_own_commands_is_offered(): void
    {
        $offered = array_filter(array_keys(Artisan::all()), static fn (string $name): bool => str_starts_with($name, 'passport:'));

        $this->assertSame([], array_values($offered));
    }

    /**
     * Start the server's Passport again, as a new process would after the pair is replaced.
     */
    private function restartServer(): void
    {
        $this->app->make('config')->set(['passport.private_key' => null, 'passport.public_key' => null]);
        foreach ([AuthorizationServer::class, ResourceServer::class, PersonalAccessTokenFactory::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $this->app->make('auth')->forgetGuards();
    }
}
