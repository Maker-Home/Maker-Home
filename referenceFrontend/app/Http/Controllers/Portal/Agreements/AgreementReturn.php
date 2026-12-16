<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\Support\Addresses\Addresses;
use App\Support\Ids;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where the page that signs an agreement comes back to (docs/design.md AGR-5): the session's panel it was
 * opened from, named by the session's id in the field `session` of its address or its form; the member's
 * home, named by `from=home`; or else the person's profile. Only a session's id or the one word for the
 * home is taken, never an address, so the page leads nowhere else.
 */
final readonly class AgreementReturn
{
    /** The field, in the page's address and in its form, that names the session to come back to. */
    public const string EVENT = 'session';

    /** The field, in the page's address and in its form, that names the home as the page to come back to. */
    public const string FROM = 'from';

    /** The value of {@see FROM} for the member's home. */
    public const string FROM_HOME = 'home';

    /** What a session's id looks like, as the session's page takes it. */
    private const string EVENT_ID = Ids::REGEX;

    /**
     * @param  ?string  $sessionId  The session whose panel the page comes back to; null for the home or the profile.
     * @param  bool  $home  Whether the page comes back to the member's home, where it names no session.
     */
    private function __construct(public ?string $sessionId, public bool $home) {}

    /**
     * Where a request to the page or its form comes back to: the session it names, where it names one
     * that looks like a session's id; the home, where it names the home; or else the profile.
     *
     * @param  Request  $request  The page's request, or its form's.
     */
    public static function of(Request $request): self
    {
        $sent = $request->input(self::EVENT, $request->query(self::EVENT));
        $sessionId = is_string($sent) && preg_match(self::EVENT_ID, $sent) === 1 ? $sent : null;
        $from = $request->input(self::FROM, $request->query(self::FROM));

        return new self($sessionId, $sessionId === null && $from === self::FROM_HOME);
    }

    /**
     * The address it comes back to.
     *
     * @param  UrlGenerator  $urls  The routes.
     * @param  Addresses  $addresses  The session's page, by its id.
     */
    public function url(UrlGenerator $urls, Addresses $addresses): string
    {
        if ($this->sessionId !== null) {
            return $addresses->sessionById($this->sessionId);
        }

        return $urls->route($this->home ? 'portal.home' : 'portal.profile');
    }

    /**
     * The words of the way back.
     */
    public function label(): string
    {
        if ($this->sessionId !== null) {
            return 'Back to the session';
        }

        return $this->home ? 'Back to home' : 'Back to your profile';
    }

    /**
     * What the page's own address and its form carry, so the way back is kept: the session, the home, or
     * nothing.
     *
     * @return array<string, string>
     */
    public function carried(): array
    {
        if ($this->sessionId !== null) {
            return [self::EVENT => $this->sessionId];
        }

        return $this->home ? [self::FROM => self::FROM_HOME] : [];
    }
}
