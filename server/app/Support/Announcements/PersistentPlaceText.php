<?php

declare(strict_types=1);

namespace App\Support\Announcements;

use App\Enums\Announcements\PersistentPlaceFit;

/**
 * What a persistent place should hold (docs/design.md MSG-12): the text it held before, whole, then each
 * current announcement that ticked it, the one that started first leading, each joined by " | ", within the
 * most characters the place holds. Each announcement that fits whole is added; the first that does not is
 * cut to the room left, its end trimmed of white space and ended with an ellipsis, where at least one of its
 * characters fits before the ellipsis, and else left out; every one after it is left out. Where the text held
 * before alone passes the most, it is the text and every announcement is left out. Characters are counted as
 * a person counts them, one for each code point.
 *
 * The job that keeps the places and the read of where an announcement stands both work it out here, and
 * nothing else does.
 */
final readonly class PersistentPlaceText
{
    /** What joins the text held before and each announcement. */
    public const string SEPARATOR = ' | ';

    /** What ends an announcement cut to the room left: one character. */
    public const string ELLIPSIS = '…';

    /**
     * @param  string  $text  The whole text the place should hold.
     * @param  array<int, PersistentPlaceFit>  $fits  How much of each announcement it holds, by the announcement's row key.
     * @param  array<int, string>  $parts  The part of each announcement in it, whole or cut, by row key; none for one left out.
     */
    private function __construct(
        public string $text,
        public array $fits,
        public array $parts,
    ) {}

    /**
     * Work it out.
     *
     * @param  string  $heldBefore  The text the place held before.
     * @param  list<array{id: int, short: string}>  $announcements  The current announcements that ticked it, in the order of their start, then of their row key, each with its title and body ({@see AnnouncementText::short()}).
     * @param  int  $most  The most characters the place holds.
     */
    public static function of(string $heldBefore, array $announcements, int $most): self
    {
        $text = $heldBefore;
        $fits = [];
        $parts = [];
        $full = mb_strlen($heldBefore) > $most;
        foreach ($announcements as $announcement) {
            if ($full) {
                $fits[$announcement['id']] = PersistentPlaceFit::LeftOut;

                continue;
            }
            $joined = $text === '' ? '' : $text.self::SEPARATOR;
            if (mb_strlen($joined) + mb_strlen($announcement['short']) <= $most) {
                $text = $joined.$announcement['short'];
                $fits[$announcement['id']] = PersistentPlaceFit::Whole;
                $parts[$announcement['id']] = $announcement['short'];

                continue;
            }
            $full = true;
            $room = $most - mb_strlen($joined) - mb_strlen(self::ELLIPSIS);
            $cut = $room < 1 ? '' : (string) preg_replace('/\s+$/u', '', mb_substr($announcement['short'], 0, $room));
            if ($cut === '') {
                $fits[$announcement['id']] = PersistentPlaceFit::LeftOut;

                continue;
            }
            $text = $joined.$cut.self::ELLIPSIS;
            $fits[$announcement['id']] = PersistentPlaceFit::Cut;
            $parts[$announcement['id']] = $cut.self::ELLIPSIS;
        }

        return new self($text, $fits, $parts);
    }

    /**
     * How much of an announcement it holds; left out for one it was not given.
     *
     * @param  int  $id  The announcement's row key.
     */
    public function fit(int $id): PersistentPlaceFit
    {
        return $this->fits[$id] ?? PersistentPlaceFit::LeftOut;
    }

    /**
     * The part of an announcement in it, whole or cut; null for one left out.
     *
     * @param  int  $id  The announcement's row key.
     */
    public function part(int $id): ?string
    {
        return $this->parts[$id] ?? null;
    }
}
