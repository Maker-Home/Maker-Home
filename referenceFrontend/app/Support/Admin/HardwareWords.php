<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Hardware;
use App\ApiClient\HardwareKind;
use App\ApiClient\HardwareState;

/**
 * What the Hardware page says of a piece of hardware (docs/design.md D38, INT-14): its kind, where it is
 * and its heartbeat, in plain words. Every word is worked out from what the API answered, and decides
 * nothing.
 */
final readonly class HardwareWords
{
    /** What a person is told where a piece that works is to be set up again. */
    public const string WORKING_NOT_SET_UP = 'This hardware is working. Cut it off first to set it up again.';

    /**
     * A kind in words.
     *
     * @param  HardwareKind|string  $kind  The kind, as a case of the client's enum or as the text the API sent.
     */
    public static function kind(HardwareKind|string $kind): string
    {
        return match ($kind) {
            HardwareKind::Reader => 'Reader',
            default => Words::of($kind),
        };
    }

    /**
     * Where a piece is, in words.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function where(Hardware $hardware): string
    {
        return $hardware->place === null ? 'Nowhere yet' : $hardware->place->name;
    }

    /**
     * Its heartbeat, in words, seen from a moment: whether it is set up, and when it was last heard.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    public static function heartbeat(Hardware $hardware, \DateTimeInterface $now): string
    {
        $heard = $hardware->heartbeat->lastHeardAt;

        return match (true) {
            $hardware->state === HardwareState::Retired => 'Retired',
            $hardware->state === HardwareState::NotSetUp => 'Not set up',
            $hardware->state === HardwareState::CutOff => 'Cut off',
            $hardware->heartbeat->connected => 'Connected',
            $heard === null => 'Never heard',
            $hardware->heartbeat->quiet => 'Not heard since '.self::ago($heard, $now),
            default => 'Heard '.self::ago($heard, $now),
        };
    }

    /**
     * How long ago a moment was, to the second under a minute, as a heartbeat is read.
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
        return $hardware->state === HardwareState::NotSetUp || $hardware->state === HardwareState::CutOff;
    }
}
