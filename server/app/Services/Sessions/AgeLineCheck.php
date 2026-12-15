<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\AgeLine;
use App\Support\People\AgeBand;
use App\Support\Refusal;
use App\Support\Sessions\AgeLines;
use App\Support\Sessions\AgeLineSettings;

/**
 * The one check of the age lines a program, a session, a tool or an area is given, and the one reading of
 * them for every band (docs/design.md AGE-2, AGE-4). A line is named by the age its band starts at. The bands are a
 * setting, so they are read as they are set at the moment each question is asked, and never copied:
 * a line given for an age that starts no band now is refused, and a band added since a line was
 * recorded reads alone until it is given one.
 *
 * It is the one reader of each band's default line, the setting `ageBandDefaultLines`
 * ({@see AgeLineSettings}, AGE-3, PRM-13), which a new tool, area or program starts from: a default is
 * copied into the new record's own lines when it is made, and a default for an age that starts no band
 * as the bands are set then is left out.
 */
final readonly class AgeLineCheck
{
    /** The input field a program's or a session's lines are sent in, which a refusal names with each line's place in it. */
    public const string FIELD = 'whoCanCome.ageLines';

    /**
     * @param  PersonAges  $ages  The age bands as they are set now.
     * @param  SettingsReader  $settings  Each band's default line.
     */
    public function __construct(
        private PersonAges $ages,
        private SettingsReader $settings,
    ) {}

    /**
     * Each band's default line as the setting gives it, for the bands as they are set now: an entry whose
     * age starts no band is left out, and a band with no entry has no line, so it reads alone.
     */
    public function defaults(): AgeLines
    {
        $set = AgeLineSettings::lines($this->settings->structured(AgeLineSettings::DEFAULT_LINES));
        if (is_string($set)) {
            return new AgeLines([]);
        }
        $all = $set->all();
        $defaults = [];
        foreach ($this->ages->listBands() as $band) {
            if (isset($all[$band->from])) {
                $defaults[$band->from] = $all[$band->from];
            }
        }

        return new AgeLines($defaults);
    }

    /**
     * The lines a new record starts with: each band's line as given, else its default, else none.
     *
     * @param  AgeLines  $given  The lines given, checked.
     */
    public function startingFrom(AgeLines $given): AgeLines
    {
        return new AgeLines($given->all() + $this->defaults()->all());
    }

    /**
     * The lines as given, once each names a band as the bands are set now and no band is given twice.
     *
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  The lines as sent, each with the age its band starts at.
     * @param  string  $field  The input field the lines were sent in: a program's or a session's by default, `ageLines` for a tool's or an area's.
     * @return AgeLines|Refusal The lines, or `ageBandUnknown` for a line whose age starts no band, or `invalidArgument` for a band given two lines. Either names the line at fault as `<the field>.<its place>.fromAge`.
     */
    public function check(array $lines, string $field = self::FIELD): AgeLines|Refusal
    {
        $starts = array_map(static fn (AgeBand $band): int => $band->from, $this->ages->listBands());
        $checked = [];
        foreach ($lines as $place => $given) {
            $at = $field.'.'.$place.'.fromAge';
            if (! in_array($given['fromAge'], $starts, true)) {
                $named = implode(', ', $starts);

                return new Refusal(
                    RefusalCode::AgeBandUnknown,
                    "No age group starts at {$given['fromAge']}. The bands start at {$named}.",
                    "fromAge {$given['fromAge']} starts no age band; the bands start at {$named}.",
                    [$at => "No age group starts at {$given['fromAge']}."],
                );
            }
            if (isset($checked[$given['fromAge']])) {
                return new Refusal(
                    RefusalCode::InvalidArgument,
                    "The band that starts at {$given['fromAge']} is given two lines. Give it one.",
                    "fromAge {$given['fromAge']} is given more than one line.",
                    [$at => 'This band is given a line already.'],
                );
            }
            $checked[$given['fromAge']] = $given['line'];
        }

        return new AgeLines($checked);
    }

    /**
     * Whether lines ask a person's age: some band as the bands are set now has a line that is not alone,
     * so a person's date of birth decides whether they may come (EVT-4).
     *
     * @param  AgeLines  $lines  The lines as recorded.
     */
    public function asksAge(AgeLines $lines): bool
    {
        foreach ($this->forEveryBand($lines) as $band) {
            if ($band['line'] !== AgeLine::Alone) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line of every band as the bands are set now, youngest first: a band with no line reads alone,
     * and a line for an age that no longer starts a band is not among them.
     *
     * @param  AgeLines  $lines  The lines as recorded.
     * @return list<array{band: AgeBand, line: AgeLine}>
     */
    public function forEveryBand(AgeLines $lines): array
    {
        return array_map(
            static fn (AgeBand $band): array => ['band' => $band, 'line' => $lines->lineFor($band->from)],
            $this->ages->listBands(),
        );
    }
}
