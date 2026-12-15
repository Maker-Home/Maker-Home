<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\AgeLine;
use App\ApiClient\ProgramAudience;
use App\ApiClient\WhoCanCome;
use App\ApiClient\WhoCanComeInput;
use App\ApiClient\WhoCanComeInputAgeLines;
use App\ApiClient\WhoCanComeLine;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * Who can come, as the one section of an admin's form draws and sends it (docs/design.md R570, AGE-4):
 * the program's form and a session's form alike, through <x-feature::sessions.who-can-come>. It is sent whole, as the
 * operations take it (`whoCanCome`): who it is for, and the line for each age band the form drew. The form
 * also carries what the section was drawn with, under {@see DRAWN}, so a change sends the group only where
 * something in it was chosen otherwise.
 */
final readonly class WhoCanComeForm
{
    /** The field the section is sent in: `whoCanCome[audience]`, `whoCanCome[ageLines][0][fromAge]`, `whoCanCome[ageLines][0][line]`. */
    public const string FIELD = 'whoCanCome';

    /** The field that holds what the section was drawn with. */
    public const string DRAWN = 'whoCanComeDrawn';

    /** What the first row offers, by the value sent. */
    public const array AUDIENCES = [
        'everyone' => 'Everyone',
        'members' => 'Members only',
    ];

    /**
     * The section as it was sent; null where it was not sent at all.
     *
     * @param  Request  $request  The form.
     * @param  array<string, string>  $faults  The fields at fault, which a choice that cannot be sent joins.
     */
    public static function read(Request $request, array &$faults): ?WhoCanComeInput
    {
        $group = FormInput::group($request, self::FIELD);
        if ($group === []) {
            return null;
        }
        $audience = ProgramAudience::tryFrom(is_string($group['audience'] ?? null) ? $group['audience'] : '');
        if ($audience === null) {
            $faults[self::FIELD.'.audience'] = 'Choose who it is for.';
        }
        $lines = [];
        foreach (array_values(is_array($group['ageLines'] ?? null) ? $group['ageLines'] : []) as $place => $given) {
            $given = is_array($given) ? $given : [];
            $fromAge = FormInput::wholeNumberOf(is_string($given['fromAge'] ?? null) ? $given['fromAge'] : '');
            $line = AgeLine::tryFrom(is_string($given['line'] ?? null) ? $given['line'] : '');
            if ($fromAge === null || $line === null) {
                $faults[self::FIELD.'.ageLines.'.$place.'.line'] = 'Choose one of the three.';

                continue;
            }
            $lines[] = new WhoCanComeInputAgeLines($fromAge, $line);
        }

        return $audience === null ? null : new WhoCanComeInput($audience, $lines);
    }

    /**
     * Who can come on a new record's form: everyone, and each of the organization's age bands on its own.
     *
     * @param  list<int>  $bands  The age each band starts at, youngest first.
     */
    public static function newGroup(array $bands): WhoCanCome
    {
        $lines = [];
        foreach ($bands as $place => $fromAge) {
            $next = $bands[$place + 1] ?? null;
            $lines[] = new WhoCanComeLine($fromAge, $next === null ? null : $next - 1, AgeLine::Alone);
        }

        return new WhoCanCome(ProgramAudience::Everyone, $lines);
    }

    /**
     * Whether the section was sent otherwise than the page drew it: always, where the page drew none.
     *
     * @param  Request  $request  The form.
     * @param  WhoCanComeInput  $sent  The section as sent.
     */
    public static function changed(Request $request, WhoCanComeInput $sent): bool
    {
        $drawn = FormInput::text($request, self::DRAWN);

        return $drawn === '' || $drawn !== self::fingerprintOf($sent->audience, array_map(static fn (WhoCanComeInputAgeLines $line): array => [$line->fromAge, $line->line], $sent->ageLines));
    }

    /**
     * What a section drawn from an answer is carried as, to be told apart from what is sent.
     *
     * @param  WhoCanCome  $group  The answer.
     */
    public static function drawnFrom(WhoCanCome $group): string
    {
        return self::fingerprintOf($group->audience, array_map(static fn (WhoCanComeLine $line): array => [$line->fromAge, $line->line], $group->ageLines));
    }

    /**
     * One line of text that says a whole section.
     *
     * @param  ProgramAudience|string  $audience  Who it is for.
     * @param  list<array{0: int, 1: AgeLine|string}>  $lines  Each band's age and line.
     */
    private static function fingerprintOf(ProgramAudience|string $audience, array $lines): string
    {
        $words = [$audience instanceof ProgramAudience ? $audience->value : $audience];
        foreach ($lines as [$fromAge, $line]) {
            $words[] = $fromAge.':'.($line instanceof AgeLine ? $line->value : $line);
        }

        return implode(' ', $words);
    }
}
