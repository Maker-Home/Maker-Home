<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Enums\EventGround\AgeLine;
use App\Enums\SettingType;
use App\Services\EventGround\AgeLineCheck;
use App\Support\SettingDeclaration;

/**
 * The setting of each age band's default line (docs/design.md AGE-3, PRM-13): `ageBandDefaultLines`, a
 * list of lines, each named by the age the band it is for starts at, as the lines an operation takes. A
 * new tool, area or course starts from it: each band's default is copied into the new record's own lines
 * when it is made ({@see AgeLineCheck::startingFrom()}). A band with no entry, and an entry whose age
 * starts no band as the bands are set when a record is made, give alone. It starts empty, so every band
 * starts alone, and a change of it changes nothing already made. Its check and its reader are one
 * function, {@see self::lines()}, so a value the check lets through is always one the reader reads.
 */
final readonly class AgeLineSettings
{
    /** Each age band's default line. */
    public const string DEFAULT_LINES = 'ageBandDefaultLines';

    /** The most entries the setting holds, as a course's limit of lines. */
    public const int MOST = 20;

    /** The greatest age an entry may name, in whole years. */
    public const int OLDEST = 150;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::DEFAULT_LINES, SettingType::Structured, [])];
    }

    /**
     * What is wrong with a value of the default lines; null for none.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value sent.
     */
    public static function linesProblem(string|int|bool|array $value): ?string
    {
        $lines = is_array($value) ? self::lines($value) : 'The default lines are a list of lines, each with the age its band starts at.';

        return is_string($lines) ? $lines : null;
    }

    /**
     * The lines a stored value of `ageBandDefaultLines` makes, or what is wrong with it: a list of at most
     * {@see MOST} entries, each `{"fromAge": a whole number from 0 to 150, "line": "alone", "withGuardian"
     * or "notAtAll"}`, no age given twice.
     *
     * @param  array<array-key, mixed>  $value  The value as stored.
     * @return AgeLines|string The lines, keyed by the age each band starts at, or the problem, for the person who set it.
     */
    public static function lines(array $value): AgeLines|string
    {
        if (! array_is_list($value)) {
            return 'The default lines are a list of lines, each with the age its band starts at.';
        }
        if (count($value) > self::MOST) {
            return 'Give at most '.self::MOST.' default lines.';
        }
        $lines = [];
        foreach ($value as $entry) {
            if (! is_array($entry) || (array_keys($entry) !== ['fromAge', 'line'] && array_keys($entry) !== ['line', 'fromAge'])) {
                return 'Each default line has a fromAge and a line, and nothing else.';
            }
            $fromAge = $entry['fromAge'];
            if (! is_int($fromAge) || $fromAge < 0 || $fromAge > self::OLDEST) {
                return 'A fromAge is a whole number of years from 0 to '.self::OLDEST.'.';
            }
            $line = is_string($entry['line']) ? AgeLine::tryFrom($entry['line']) : null;
            if ($line === null) {
                return 'A line is alone, withGuardian or notAtAll.';
            }
            if (isset($lines[$fromAge])) {
                return "The age {$fromAge} is given two default lines. Give it one.";
            }
            $lines[$fromAge] = $line;
        }

        return new AgeLines($lines);
    }
}
