<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Enums\SignIn\SignInSessionEnd;
use App\Jobs\SignIn\PurgeOAuthRows;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\Scheduling\BuiltInSchedule;
use App\Support\SignIn\SignInSettings;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * The daily purge of the OAuth library's rows (docs/design.md D154, API-14, API-15): a one-time code, a
 * token and a renewal value go once their end passed more than the idle limit ago, and not before. A
 * renewal value used and so revoked stays as long as that, so presenting it again still ends its
 * session; a token stays while a renewal value names it.
 */
final class PurgeOAuthRowsTest extends SignInTestCase
{
    private const int IDLE_SECONDS = 600;

    private const string MOMENT = 'Y-m-d H:i:sP';

    public function test_the_purge_is_scheduled_daily_by_the_sign_in_part(): void
    {
        $daily = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->expression === '0 0 * * *') {
                $daily[] = BuiltInSchedule::keyOf($event);
            }
        }

        $this->assertContains(PurgeOAuthRows::class, $daily);
    }

    public function test_rows_go_only_once_their_end_passed_more_than_the_idle_limit_ago(): void
    {
        $this->settings->set(SignInSettings::IDLE_SECONDS, self::IDLE_SECONDS);
        $line = now()->utc()->subSeconds(self::IDLE_SECONDS);
        $gone = $this->callers->signedIn();
        $this->tokenAddress($this->renewForm($gone, $gone['refreshToken']))->assertStatus(200);
        $ranOutRecently = $this->callers->signedIn();
        $namedByARenewal = $this->callers->signedIn();
        $live = $this->callers->signedIn();
        $goneRows = $this->rowsOf($gone['session']);
        $this->assertSame([1, 2, 2], array_map('count', $goneRows));
        $this->endAt($goneRows, $line->copy()->subMinute(), $line->copy()->subMinute(), $line->copy()->subMinute());
        $this->endAt($this->rowsOf($ranOutRecently['session']), $line->copy()->addMinute(), $line->copy()->addMinute(), $line->copy()->addMinute());
        $this->endAt($this->rowsOf($namedByARenewal['session']), $line->copy()->addMinute(), $line->copy()->subMinute(), $line->copy()->addMinute());
        $kept = array_map(fn (array $signedIn): array => $this->rowsOf($signedIn['session']), [$ranOutRecently, $namedByARenewal, $live]);

        $log = $this->purge();

        $this->assertSame([[], [], []], $this->rowsOf($gone['session']), 'Every row that ran out more than the idle limit ago goes.');
        $this->assertSame(0, DB::table('oauth_refresh_tokens')->whereIn('id', $goneRows[2])->count());
        $this->assertSame($kept, array_map(fn (array $signedIn): array => $this->rowsOf($signedIn['session']), [$ranOutRecently, $namedByARenewal, $live]),
            'A row that ran out less than the idle limit ago stays, a token stays while a renewal value names it, and a live row stays.');
        $this->assertTrue($log->has('info', 'OAuth rows purged'));
    }

    public function test_a_used_renewal_value_the_purge_keeps_still_ends_its_session_when_presented_again(): void
    {
        $this->settings->set(SignInSettings::IDLE_SECONDS, self::IDLE_SECONDS);
        $signedIn = $this->callers->signedIn();
        $this->tokenAddress($this->renewForm($signedIn, $signedIn['refreshToken']))->assertStatus(200);

        $this->purge();
        $again = $this->tokenAddress($this->renewForm($signedIn, $signedIn['refreshToken']));

        $again->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(SignInSessionEnd::RenewalReused, $this->stored($signedIn['session'])->end_reason);
    }

    /**
     * Set when a session's rows end, as if they had been issued earlier.
     *
     * @param  array{0: list<string>, 1: list<string>, 2: list<string>}  $rows  Its codes, tokens and renewal values.
     * @param  CarbonInterface  $codes  When its codes end.
     * @param  CarbonInterface  $tokens  When its tokens end.
     * @param  CarbonInterface  $renewals  When its renewal values end.
     */
    private function endAt(array $rows, CarbonInterface $codes, CarbonInterface $tokens, CarbonInterface $renewals): void
    {
        DB::table('oauth_auth_codes')->whereIn('id', $rows[0])->update(['expires_at' => $codes->format(self::MOMENT)]);
        DB::table('oauth_access_tokens')->whereIn('id', $rows[1])->update(['expires_at' => $tokens->format(self::MOMENT)]);
        DB::table('oauth_refresh_tokens')->whereIn('id', $rows[2])->update(['expires_at' => $renewals->format(self::MOMENT)]);
    }

    /**
     * The ids of a session's codes, tokens and renewal values, each list in order.
     *
     * @param  SignInSession  $session  The session.
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private function rowsOf(SignInSession $session): array
    {
        $codes = DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->orderBy('id')->pluck('id')->all();
        $tokens = DB::table('oauth_access_tokens')->where('user_id', $session->public_id)->orderBy('id')->pluck('id')->all();
        $renewals = DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens)->orderBy('id')->pluck('id')->all();

        return [array_values(array_map('strval', $codes)), array_values(array_map('strval', $tokens)), array_values(array_map('strval', $renewals))];
    }

    /**
     * The form that renews a token.
     *
     * @param  array{client: Client, secret: string}  $signedIn  The browser's sign-in.
     * @param  string  $refreshToken  The renewal value.
     * @return array<string, string>
     */
    private function renewForm(array $signedIn, string $refreshToken): array
    {
        return [
            'grant_type' => 'refresh_token',
            'client_id' => $signedIn['client']->public_id,
            'client_secret' => $signedIn['secret'],
            'refresh_token' => $refreshToken,
        ];
    }

    /**
     * Run the purge as the scheduler does, with a log of its own.
     */
    private function purge(): MemoryLogger
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->call([new PurgeOAuthRows, 'handle']);

        return $log;
    }
}
