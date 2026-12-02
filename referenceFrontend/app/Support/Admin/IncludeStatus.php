<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\RefusalCode;
use App\Support\Api\ShownRefusal;

/**
 * Why an include a page asked for beside a record was not given, though the caller may be given it
 * (docs/design.md API-25, R579): it waits until the caller confirms it is them, or the server could not
 * read it just then and it may be asked for again. The card draws the sentence in its place.
 */
enum IncludeStatus: string
{
    /** Held back until the caller confirms it is them. */
    case Waiting = 'waiting';

    /** Offered and not given: the server could not read it just then. */
    case Failed = 'failed';

    /**
     * What the card says in its place.
     */
    public function sentence(): string
    {
        return match ($this) {
            self::Waiting => 'Confirm it is you to see this.',
            self::Failed => 'This could not be read just now.',
        };
    }

    /**
     * The sentence as a card that draws a list's refusal in its place draws it: held back as a refusal
     * that asks the caller to confirm it is them, and one not given as one the server could not answer.
     */
    public function shown(): ShownRefusal
    {
        return new ShownRefusal(match ($this) {
            self::Waiting => RefusalCode::ReauthenticationNeeded->value,
            self::Failed => RefusalCode::Unavailable->value,
        }, $this->sentence());
    }

    /**
     * Why an include a read was asked for was not given, as a card draws it in its place: held back or not
     * given as {@see self::shown()} says it; and, where the read did not offer it, so the caller may not be
     * given it, that they do not have permission to see it, as a refusal for a missing permission says it.
     *
     * @param  list<\BackedEnum|string>|null  $includable  The includes the read offers this caller.
     * @param  list<\BackedEnum|string>|null  $includeWaiting  The includes held back until the caller confirms it is them.
     * @param  \BackedEnum  $include  The include asked for and not given.
     * @param  string  $what  What the include holds, as the sentence names it: "this item's waitlist".
     */
    public static function shownOf(?array $includable, ?array $includeWaiting, \BackedEnum $include, string $what): ShownRefusal
    {
        return self::of($includable, $includeWaiting, $include)?->shown()
            ?? new ShownRefusal(RefusalCode::PermissionMissing->value, sprintf('You do not have permission to see %s.', $what));
    }

    /**
     * Why an include a read was asked for was not given, from the read's own lists: held back where it waits
     * (`includeWaiting`), not given where it was offered (`includable`); null where the caller may not be
     * given it.
     *
     * @param  list<\BackedEnum|string>|null  $includable  The includes the read offers this caller.
     * @param  list<\BackedEnum|string>|null  $includeWaiting  The includes held back until the caller confirms it is them.
     * @param  \BackedEnum  $include  The include asked for and not given.
     */
    public static function of(?array $includable, ?array $includeWaiting, \BackedEnum $include): ?self
    {
        $among = static fn (?array $names): bool => array_any($names ?? [], static fn (\BackedEnum|string $named): bool => $named === $include || $named === $include->value);

        return match (true) {
            $among($includeWaiting) => self::Waiting,
            $among($includable) => self::Failed,
            default => null,
        };
    }
}
