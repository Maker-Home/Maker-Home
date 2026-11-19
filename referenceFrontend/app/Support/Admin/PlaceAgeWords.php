<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AgeLine;
use App\ApiClient\PlaceAgeLine;

/**
 * The words of a tool's or an area's age rules (docs/design.md AGE-4, PRM-13): what each of the three
 * settings does there, as the Age rules card says of a band's line in force, and as the form labels each
 * choice, so the choice shows who it lets in or shuts out before it is saved. Nothing here works out a
 * line: the line in force and the area that sets it are the API's.
 */
final class PlaceAgeWords
{
    /** What a line in force does, as the card says it, by the line's value. */
    public const array IN_FORCE = [
        'alone' => 'Let in by themselves',
        'withGuardian' => 'Let in only while their guardian is present',
        'notAtAll' => 'Shut out',
    ];

    /** Each choice of the form, by the line's value: the setting and who it lets in or shuts out. */
    public const array CHOICES = [
        'alone' => 'Alone: let in by themselves',
        'withGuardian' => 'With a guardian: let in only while their guardian is present',
        'notAtAll' => 'Not at all: shut out',
    ];

    /**
     * What a line does, as the card says it.
     *
     * @param  AgeLine|string  $line  The line the API answered.
     */
    public static function inForce(AgeLine|string $line): string
    {
        $value = self::value($line);

        return self::IN_FORCE[$value] ?? Words::of($value);
    }

    /**
     * A line's value, as the form sends it.
     *
     * @param  AgeLine|string  $line  The line the API answered.
     */
    public static function value(AgeLine|string $line): string
    {
        return $line instanceof AgeLine ? $line->value : $line;
    }

    /**
     * Whether the API answered every band's line in force as alone, so the card says every age is let in.
     *
     * @param  list<PlaceAgeLine>  $lines  The place's lines, as the API answered them.
     */
    public static function everyAgeAlone(array $lines): bool
    {
        foreach ($lines as $line) {
            if (self::value($line->lineInForce) !== AgeLine::Alone->value) {
                return false;
            }
        }

        return true;
    }
}
