<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where the page that signs an agreement comes back to (docs/design.md AGR-5): the event's panel it was
 * opened from, named by the event's id in the field `event` of its address or its form, or else the
 * person's profile. Only an event's id is taken, never an address, so the page leads nowhere else.
 */
final readonly class AgreementReturn
{
    /** The field, in the page's address and in its form, that names the event to come back to. */
    public const string EVENT = 'event';

    /** What an event's id looks like, as the event's page takes it. */
    private const string EVENT_ID = '/^[A-Za-z0-9]{22,64}$/';

    /**
     * @param  ?string  $eventId  The event whose panel the page comes back to; null for the profile.
     */
    private function __construct(public ?string $eventId) {}

    /**
     * Where a request to the page or its form comes back to: the event it names, where it names one
     * that looks like an event's id, or else the profile.
     *
     * @param  Request  $request  The page's request, or its form's.
     */
    public static function of(Request $request): self
    {
        $sent = $request->input(self::EVENT, $request->query(self::EVENT));

        return new self(is_string($sent) && preg_match(self::EVENT_ID, $sent) === 1 ? $sent : null);
    }

    /**
     * The address it comes back to.
     *
     * @param  UrlGenerator  $urls  The routes.
     */
    public function address(UrlGenerator $urls): string
    {
        return $this->eventId === null ? $urls->route('portal.profile') : $urls->route('events.event', ['eventId' => $this->eventId]);
    }

    /**
     * The words of the way back.
     */
    public function label(): string
    {
        return $this->eventId === null ? 'Back to your profile' : 'Back to the event';
    }

    /**
     * What the page's own address and its form carry, so the way back is kept: the event, or nothing.
     *
     * @return array<string, string>
     */
    public function carried(): array
    {
        return $this->eventId === null ? [] : [self::EVENT => $this->eventId];
    }
}
