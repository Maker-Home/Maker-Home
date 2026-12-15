<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\PayShare;
use App\ApiClient\Program;
use App\ApiClient\ProgramType;
use App\ApiClient\Session;

/**
 * What the Instructor pay card of a program's page and of a class's page draws (docs/design.md INS-3):
 * the arrangement in one line ({@see PayArrangementWords}), whether a class follows its program, and, for
 * a class taught by more than one, each instructor's percent and whether they are equal parts. It is drawn
 * only where the answer the page already read carries the arrangement, which the API gives only to a person
 * who may read the pay of instructors, and on a session only for a class. The card draws no press: the
 * arrangement is set on the program's or the class's page ({@see InstructorPayGroup}).
 */
final readonly class InstructorPayCard
{
    /**
     * The card of a program's page.
     *
     * @param  Program  $program  The program, as readProgram answered it.
     * @return ?array{line: string, fromProgram: bool, shares: list<PayShare>, sharesEqual: bool} Null where the card is not drawn.
     */
    public function ofProgram(Program $program): ?array
    {
        if ($program->payArrangement === null) {
            return null;
        }

        return [
            'line' => PayArrangementWords::line($program->payArrangement),
            'fromProgram' => false,
            'shares' => [],
            'sharesEqual' => false,
        ];
    }

    /**
     * The card of a session's page.
     *
     * @param  Session  $session  The session, as readSession answered it.
     * @return ?array{line: string, fromProgram: bool, shares: list<PayShare>, sharesEqual: bool} Null where the card is not drawn.
     */
    public function ofEvent(Session $session): ?array
    {
        $arrangement = $session->payArrangement;
        if ($arrangement === null || $session->type !== ProgramType::ClassValue) {
            return null;
        }
        $several = count($arrangement->shares) > 1;

        return [
            'line' => PayArrangementWords::line($arrangement),
            'fromProgram' => $arrangement->fromProgram,
            'shares' => $several ? $arrangement->shares : [],
            'sharesEqual' => $several && $arrangement->sharesEqual,
        ];
    }
}
