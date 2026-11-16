<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where the page that signs an agreement comes back to (docs/design.md AGR-5): the event's panel it was
 * opened from, named by the event's id in the field `event` of its address or its form; the member's
 * home, named by `from=home`; or else the person's profile. Only an event's id or the one word for the
 * home is taken, never an address, so the page leads nowhere else.
 */
final readonly class AgreementReturn
{
    /** The field, in the page's address and in its form, that names the event to come back to. */
    public const string EVENT = 'event';

    /** The field, in the page's address and in its form, that names the home as the page to come back to. */
    public const string FROM = 'from';

    /** The value of {@see FROM} for the member's home. */
    public const string FROM_HOME = 'home';

    /** What an event's id looks like, as the event's page takes it. */
    private const string EVENT_ID = '/^[A-Za-z0-9]{22,64}$/';

    /**
     * @param  ?string  $eventId  The event whose panel the page comes back to; null for the home or the profile.
     * @param  bool  $home  Whether the page comes back to the member's home, where it names no event.
     */
    private function __construct(public ?string $eventId, public bool $home) {}

    /**
     * Where a request to the page or its form comes back to: the event it names, where it names one
     * that looks like an event's id; the home, where it names the home; or else the profile.
     *
     * @param  Request  $request  The page's request, or its form's.
     */
    public static function of(Request $request): self
    {
        $sent = $request->input(self::EVENT, $request->query(self::EVENT));
        $eventId = is_string($sent) && preg_match(self::EVENT_ID, $sent) === 1 ? $sent : null;
        $from = $request->input(self::FROM, $request->query(self::FROM));

        return new self($eventId, $eventId === null && $from === self::FROM_HOME);
    }

    /**
     * The address it comes back to.
     *
     * @param  UrlGenerator  $urls  The routes.
     */
    public function address(UrlGenerator $urls): string
    {
        if ($this->eventId !== null) {
            return $urls->route('events.event', ['eventId' => $this->eventId]);
        }

        return $urls->route($this->home ? 'portal.home' : 'portal.profile');
    }

    /**
     * The words of the way back.
     */
    public function label(): string
    {
        if ($this->eventId !== null) {
            return 'Back to the event';
        }

        return $this->home ? 'Back to home' : 'Back to your profile';
    }

    /**
     * What the page's own address and its form carry, so the way back is kept: the event, the home, or
     * nothing.
     *
     * @return array<string, string>
     */
    public function carried(): array
    {
        if ($this->eventId !== null) {
            return [self::EVENT => $this->eventId];
        }

        return $this->home ? [self::FROM => self::FROM_HOME] : [];
    }
}
