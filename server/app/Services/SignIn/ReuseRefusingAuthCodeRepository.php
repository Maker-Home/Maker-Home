<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Illuminate\Database\Query\Builder;
use Laravel\Passport\Bridge\AuthCodeRepository;

/**
 * Passport's store of one-time codes, with what the library does not do (docs/design.md API-14, D167):
 * a code presented a second time ends the sign-in session it came from, and every token of it; and a
 * code whose session has ended is refused. One of the two overrides of Passport's internals.
 *
 * The library asks whether a code is revoked once, after it has checked the client, the code's end and
 * its seal, and before anything is issued. The answer claims the code in the same statement (revoked
 * becomes true only where it was false), so of two exchanges at once exactly one finds it unused. A
 * code claimed here and then refused for its verifier or its address is spent: the client starts again,
 * and presenting it again counts as reuse.
 */
final class ReuseRefusingAuthCodeRepository extends AuthCodeRepository
{
    /**
     * @param  WorkingStore  $working  Passport's table of codes.
     * @param  SignInSessions  $sessions  Ends the session and judges it live.
     */
    public function __construct(
        private readonly WorkingStore $working,
        private readonly SignInSessions $sessions,
    ) {}

    /**
     * Whether a code is spent: claimed now if it was not, its session ended if it already was.
     *
     * @param  string  $codeId  Passport's id of the code, from its sealed payload.
     */
    #[\Override]
    public function isAuthCodeRevoked(string $codeId): bool
    {
        $claimed = $this->working->write(WorkingTable::OauthAuthCodes, static fn (Builder $codes): int => $codes
            ->where('id', $codeId)->where('revoked', false)->update(['revoked' => true]));
        /** @var ?object{user_id: string} $code */
        $code = $this->working->table(WorkingTable::OauthAuthCodes)->where('id', $codeId)->first(['user_id']);
        if ($code === null) {
            return true;
        }
        $session = $this->sessions->find($code->user_id);
        if ($claimed === 0) {
            if ($session !== null) {
                $this->sessions->end($session, SignInSessionEnd::CodeReused);
            }

            return true;
        }

        if ($session === null || ! $this->sessions->isLive($session)) {
            return true;
        }
        $this->sessions->touch($session);

        return false;
    }
}
