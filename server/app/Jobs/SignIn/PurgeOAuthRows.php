<?php

declare(strict_types=1);

namespace App\Jobs\SignIn;

use App\Contracts\SettingsReader;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\SignIn\SignInSessionService;
use App\Support\SignIn\SignInSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Removes the OAuth library's rows that can no longer be presented (docs/design.md D154, API-14,
 * API-15): one-time codes, tokens and renewal values whose end passed more than the idle limit ago.
 * The sign-in part's service provider schedules it daily; it carries no data, so a run is the same
 * whenever it comes. It is not a queued job: the scheduler runs it in the tick.
 *
 * A row is judged by its end alone, revoked or not. A renewal value that was used is revoked, and it is
 * what the reuse check reads to find the session to end when the value comes back, so it stays at least
 * as long as the library would still take it (the library refuses a value past its end before it asks
 * whether it was used). A token stays while a renewal value names it, since the reuse check finds the
 * session through the token. A row with no end is never removed. The library's own purge, which
 * removes revoked rows at once, is not offered.
 */
final readonly class PurgeOAuthRows
{
    /**
     * Purge.
     *
     * @param  WorkingStore  $working  Passport's three tables.
     * @param  SettingsReader  $settings  The idle limit.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(WorkingStore $working, SettingsReader $settings, ClockInterface $clock, LoggerInterface $log): void
    {
        $before = CarbonImmutable::instance($clock->now())->subSeconds($settings->integer(SignInSettings::IDLE_SECONDS))
            ->format(SignInSessionService::MOMENT_FORMAT);
        $removedCodes = $working->write(WorkingTable::OauthAuthCodes, static fn (Builder $codes): int => $codes->where('expires_at', '<', $before)->delete());
        $removedRenewals = $working->write(WorkingTable::OauthRefreshTokens, static fn (Builder $renewals): int => $renewals->where('expires_at', '<', $before)->delete());
        $removedTokens = $working->write(WorkingTable::OauthAccessTokens, static fn (Builder $tokens): int => $tokens->where('expires_at', '<', $before)
            ->whereNotExists(static fn (Builder $renewals): Builder => $renewals->from(WorkingTable::OauthRefreshTokens->value)->select('id')
                ->whereColumn('oauth_refresh_tokens.access_token_id', 'oauth_access_tokens.id'))
            ->delete());
        $log->info('OAuth rows purged', ['removedCodes' => $removedCodes, 'removedTokens' => $removedTokens, 'removedRenewals' => $removedRenewals]);
    }
}
