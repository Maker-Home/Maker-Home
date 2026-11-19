<?php

/*
 * A personal token is an extension of its person's own sign-in and carries the scope everything (docs/design.md
 * API-18, API-24). Every personal token on file was made with the scope it no longer carries, which the check of a
 * caller refuses as a scope its type does not issue: each one still open is ended, as revoked, as the system's
 * doing and through the records' audit path, so the trail says it went, and its access tokens are revoked. The
 * member makes a new one. A fresh install has none, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\WorkingTable;
use App\Models\SignIn\SignInSession;
use App\Services\Audit\WorkingStore;
use App\Support\Audit\Actor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:personalTokenScope';

    /**
     * End every personal token still open, and revoke its access tokens.
     */
    public function up(): void
    {
        $now = CarbonImmutable::instance(app(ClockInterface::class)->now())->utc();
        /** @var list<string> $ended The public ids of the tokens' sessions, which their access tokens name. */
        $ended = [];
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use ($now, &$ended): void {
            $open = (new SignInSession)->newQuery()->where('type', SignInSessionType::PersonalToken->value)->whereNull('ended_at')->orderBy('id')->get();
            foreach ($open as $session) {
                $session->ended_at = $now;
                $session->end_reason = SignInSessionEnd::Revoked;
                $session->save();
                $ended[] = $session->public_id;
            }
        });
        if ($ended === []) {
            return;
        }
        $store = app(WorkingStore::class);
        $store->write(WorkingTable::OauthRefreshTokens, static fn (Builder $renewals): int => $renewals->where('revoked', false)
            ->whereIn('access_token_id', DB::table('oauth_access_tokens')->select('id')->whereIn('user_id', $ended))->update(['revoked' => true]));
        $store->write(WorkingTable::OauthAccessTokens, static fn (Builder $tokens): int => $tokens->whereIn('user_id', $ended)->where('revoked', false)->update(['revoked' => true]));
    }
};
