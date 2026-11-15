<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Models\SignIn\SignInSession;
use Illuminate\Database\Eloquent\Model;

/**
 * What one kind of sign-in session is held to (docs/design.md SEC-21, API-18 to API-20, API-24): the
 * credential its tokens are, the scopes they carry, what keeps a session of it alive, whether a factor
 * is ever proven in it, and the record its tokens were issued for. Only a browser's session is listed as
 * where its person is signed in (SEC-21), whatever a rule says.
 *
 * A session lives until it is ended; until its end (`expires_at`) where one was set when it was made;
 * while it was used within the idle limit, where the kind has one; while it is younger than the greatest
 * age, where the kind has one; and while what it was issued for still stands, where the kind says so.
 * Each limit is a setting, named here and read when asked.
 */
final readonly class SessionKindRule
{
    /**
     * @param  CredentialKind  $credential  What a token of a session of the kind is.
     * @param  \Closure(SignInSession): list<TokenScope>  $scopes  The scopes its tokens carry, exactly:
     *                                                             a token that carries any other is refused.
     * @param  ?string  $idleSetting  The setting that says how long it may sit idle; null for no such limit.
     * @param  ?string  $greatestAgeSetting  The setting that says how long it may live, used or not; null
     *                                       for none beyond its end.
     * @param  bool  $provesFactors  Whether a factor is ever proven in it.
     * @param  ?\Closure(SignInSession): ?Model  $subject  The one record its tokens were issued for, which they
     *                                                     reach alone (API-24); null for a kind whose tokens
     *                                                     are issued for no record.
     * @param  ?\Closure(SignInSession): bool  $stands  Whether what a session of the kind was issued for still
     *                                                  stands, asked each time the session is asked whether
     *                                                  it is live, after every other limit; null for a kind
     *                                                  that lives by its limits alone.
     */
    public function __construct(
        public CredentialKind $credential,
        public \Closure $scopes,
        public ?string $idleSetting,
        public ?string $greatestAgeSetting,
        public bool $provesFactors,
        public ?\Closure $subject = null,
        public ?\Closure $stands = null,
    ) {}

    /**
     * The scopes a session's tokens carry.
     *
     * @param  SignInSession  $session  A session of the kind.
     * @return list<TokenScope>
     */
    public function scopesOf(SignInSession $session): array
    {
        return ($this->scopes)($session);
    }

    /**
     * The record a session's tokens were issued for, where the kind's tokens are issued for one.
     *
     * @param  SignInSession  $session  A session of the kind.
     */
    public function subjectOf(SignInSession $session): ?Model
    {
        return $this->subject === null ? null : ($this->subject)($session);
    }

    /**
     * Whether what a session was issued for still stands; true for a kind that lives by its limits alone.
     *
     * @param  SignInSession  $session  A session of the kind.
     */
    public function stillStands(SignInSession $session): bool
    {
        return $this->stands === null || ($this->stands)($session);
    }
}
