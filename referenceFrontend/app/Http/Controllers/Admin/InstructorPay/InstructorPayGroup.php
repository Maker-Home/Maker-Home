<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\PayShare;
use App\ApiClient\Program;
use App\ApiClient\ProgramType;
use App\ApiClient\Session;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;

/**
 * What the group Instructor pay of a program's page and of a class's page draws (docs/design.md INS-3,
 * admin/instructorPay/fields.blade.php). It is drawn only where the answer the form read carries the
 * arrangement, which the API gives only to a person who may read the pay of instructors, and on a session
 * only for a class that is not canceled. Once a class's attendance is submitted its pay no longer changes,
 * with one exception (INS-3): where none was set then, it is set once, so the group is drawn for that alone,
 * with no From the program, since a program's arrangement never reaches a class already submitted, and with
 * the line that says it is set once ({@see PayArrangementWords::SET_ONCE}). It is filled from the arrangement in force, a class's program's where the class has none of
 * its own, and a flat fee for the class where nothing is set. A class's group opens with From the program,
 * ticked while the class follows its program, and a class taught by more than one has a percent for each
 * instructor, filled with the shares in force. It is drawn
 * disabled, with the kit's sentence, for a person who may not set the arrangement
 * (`setProgramPayArrangement`, `setSessionPayArrangement`), so none of it is sent.
 */
final readonly class InstructorPayGroup
{
    /**
     * @param  CurrentPerson  $access  Whether the person may set the arrangement.
     * @param  OrganizationTime  $organization  The organization's currency.
     */
    public function __construct(
        private CurrentPerson $access,
        private OrganizationTime $organization,
    ) {}

    /**
     * The group of a program's Edit.
     *
     * @param  Program  $program  The program, as readProgram answered it.
     * @return ?array{drawn: array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, hours: string, percent: string, materialsFeeCounts: bool}, shares: list<array{personId: string, name: string, percent: string}>, fromProgram: ?bool, signature: string, currency: string, whyOff: ?string, once: bool} Null where it is not drawn.
     */
    public function ofProgram(Program $program): ?array
    {
        if ($program->payArrangement === null) {
            return null;
        }

        return $this->group(PayArrangementInput::drawn($program->payArrangement), [], null, false, 'setProgramPayArrangement');
    }

    /**
     * The group of a class's page.
     *
     * @param  Session  $session  The session, as readSession answered it.
     * @return ?array{drawn: array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, hours: string, percent: string, materialsFeeCounts: bool}, shares: list<array{personId: string, name: string, percent: string}>, fromProgram: ?bool, signature: string, currency: string, whyOff: ?string, once: bool} Null where it is not drawn.
     */
    public function ofEvent(Session $session): ?array
    {
        $arrangement = $session->payArrangement;
        $submitted = $session->attendanceSubmittedAt !== null;
        if ($arrangement === null || $session->type !== ProgramType::ClassValue || $session->cancellation !== null || ($submitted && $arrangement->type !== null)) {
            return null;
        }
        $shares = array_map(static fn (PayShare $share): array => ['personId' => $share->personId, 'name' => $share->name, 'percent' => (string) $share->percent], $arrangement->shares);

        return $this->group(PayArrangementInput::drawn($arrangement), count($shares) > 1 ? $shares : [], $submitted ? null : $arrangement->fromProgram, $submitted, 'setSessionPayArrangement');
    }

    /**
     * Whether the person may change the group of a record's Edit that draws it, which keeps that Edit
     * enabled for them.
     *
     * @param  ?array{whyOff: ?string}  $group  The group; null where it is not drawn.
     */
    public static function mayChange(?array $group): bool
    {
        return $group !== null && $group['whyOff'] === null;
    }

    /**
     * The group, with the signature of what it draws.
     *
     * @param  array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, hours: string, percent: string, materialsFeeCounts: bool}  $drawn  Its fields.
     * @param  list<array{personId: string, name: string, percent: string}>  $shares  Each instructor's percent; empty where one teaches it, or for a program.
     * @param  ?bool  $fromProgram  Whether a class follows its program; null for a program, and for a class submitted with none set.
     * @param  bool  $once  Whether it is the one set of a class submitted with none set.
     * @param  string  $operation  The operation that sets it, by its id, which enables it.
     * @return array{drawn: array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, hours: string, percent: string, materialsFeeCounts: bool}, shares: list<array{personId: string, name: string, percent: string}>, fromProgram: ?bool, signature: string, currency: string, whyOff: ?string, once: bool}
     */
    private function group(array $drawn, array $shares, ?bool $fromProgram, bool $once, string $operation): array
    {
        // Where the organization's currency cannot be read the group is drawn disabled, saying so, and none of it is sent.
        $currency = $this->organization->currency();

        return [
            'drawn' => $drawn,
            'shares' => $shares,
            'fromProgram' => $fromProgram,
            'signature' => PayArrangementInput::drawnSignature($drawn, $shares, $fromProgram === true),
            'currency' => $currency instanceof ShownRefusal ? '' : $currency,
            'whyOff' => match (true) {
                ! $this->access->mayCall($operation) => NoPermission::WORDS,
                $currency instanceof ShownRefusal => $currency->message,
                default => null,
            },
            'once' => $once,
        ];
    }
}
