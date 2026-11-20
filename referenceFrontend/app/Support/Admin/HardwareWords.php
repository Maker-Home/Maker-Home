<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Hardware;
use App\ApiClient\HardwareLayout;
use App\ApiClient\HardwareState;
use App\ApiClient\HardwareType;

/**
 * What the Hardware page says of a piece of hardware (docs/design.md D38, INT-14, ACC-24): its type,
 * the types of credential it reads, its location, its status, the tool session its key holds open (ACC-9), when it was last seen, its version and its screen, in plain words. Every word is worked out
 * from what the API answered, and decides nothing.
 */
final readonly class HardwareWords
{
    /** How a time of day reads, as "6:04 PM". */
    private const string TIME = 'g:i A';

    /**
     * A type in words.
     *
     * @param  HardwareType|string  $type  The type, as a case of the client's enum or as the text the API sent.
     */
    public static function type(HardwareType|string $type): string
    {
        return match ($type) {
            HardwareType::Reader => 'Reader',
            HardwareType::WallDisplay => 'Wall display',
            default => Words::of($type),
        };
    }

    /**
     * The layouts a piece's type states, in the catalogue's order; null for a type that states none, or
     * one this frontend does not know.
     *
     * @param  Hardware  $hardware  The piece.
     * @return ?list<HardwareLayout>
     */
    public static function layouts(Hardware $hardware): ?array
    {
        return $hardware->type instanceof HardwareType ? $hardware->type->layouts() : null;
    }

    /**
     * A layout in words, None for the empty one.
     *
     * @param  HardwareLayout|string  $layout  The layout, as a case of the client's enum or as the text the API sent.
     */
    public static function layout(HardwareLayout|string $layout): string
    {
        $case = $layout instanceof HardwareLayout ? $layout : HardwareLayout::tryFrom($layout);

        return match ($case) {
            HardwareLayout::WhosHere => "Who's here",
            HardwareLayout::UpcomingEvents => 'Upcoming events',
            null => $layout === '' ? 'None' : Words::of($layout),
        };
    }

    /**
     * A piece's screen, in words: for a type that states layouts, its layout's words; for any other, the
     * layout's name as it was set, or Default for none.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function screen(Hardware $hardware): string
    {
        $layout = $hardware->screen->layout;
        if (self::layouts($hardware) !== null) {
            return self::layout($layout);
        }

        return $layout === '' ? 'Default' : $layout;
    }

    /**
     * The types of credential a piece reads, in words, in the order the API answered them, joined by
     * commas; each type's word is the Access record's (AccessRecordWords).
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function reads(Hardware $hardware): string
    {
        return implode(', ', array_map(AccessRecordWords::credentialType(...), $hardware->credentialTypes));
    }

    /**
     * A piece's location, in words.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function location(Hardware $hardware): string
    {
        return $hardware->location === null ? 'None' : $hardware->location->name;
    }

    /**
     * A piece's status, in words: the state the server worked out, or the text of one a newer server
     * sent, read as words.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function status(Hardware $hardware): string
    {
        return match ($hardware->state) {
            HardwareState::Online => 'Online',
            HardwareState::Offline => 'Offline',
            HardwareState::NotSetUp => 'Not set up',
            HardwareState::Revoked => 'Revoked',
            HardwareState::Retired => 'Deleted',
            default => Words::of($hardware->state),
        };
    }

    /**
     * The tool session a piece's key opened, in words: "In use until 6:04 PM", by when it ends, in the
     * organization's time zone; null where none is open (docs/design.md ACC-9).
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function session(Hardware $hardware, \DateTimeZone $zone): ?string
    {
        return $hardware->session === null ? null : 'In use until '.$hardware->session->endsAt->setTimezone($zone)->format(self::TIME);
    }

    /**
     * When a piece was last seen, in words, seen from a moment; null where there is nothing to say: it
     * was never seen and holds no working key.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    public static function lastSeen(Hardware $hardware, \DateTimeInterface $now): ?string
    {
        $seen = $hardware->lastSeenAt;
        if ($seen !== null) {
            return 'Last seen '.self::ago($seen, $now);
        }

        return self::hasWorkingKey($hardware) ? 'Never seen' : null;
    }

    /**
     * The software a piece runs and its version, in words, or that it is not known.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function version(Hardware $hardware): string
    {
        return $hardware->software === null ? 'Unknown' : trim($hardware->software->name.' '.($hardware->software->version ?? ''));
    }

    /**
     * Whether a key of a piece works: it is online or offline.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function hasWorkingKey(Hardware $hardware): bool
    {
        return $hardware->state === HardwareState::Online || $hardware->state === HardwareState::Offline;
    }

    /**
     * How long ago a moment was, to the second under a minute.
     *
     * @param  \DateTimeInterface  $then  The moment.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    private static function ago(\DateTimeInterface $then, \DateTimeInterface $now): string
    {
        $seconds = $now->getTimestamp() - $then->getTimestamp();

        return match (true) {
            $seconds <= 0 => 'just now',
            $seconds === 1 => '1 second ago',
            $seconds < 60 => $seconds.' seconds ago',
            default => HowLongAgo::of($then, $now),
        };
    }

    /**
     * Whether the server would take a set-up for a piece: it holds no working key and is not retired.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function mayBeSetUp(Hardware $hardware): bool
    {
        return $hardware->state === HardwareState::NotSetUp || $hardware->state === HardwareState::Revoked;
    }
}
