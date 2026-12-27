<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CreateSessionRequest;
use App\ApiClient\CreateSessionRequestAreas;
use App\ApiClient\CreateSessionRequestPlace;
use App\ApiClient\CurrentToken;
use App\ApiClient\Omitted;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SchedulableProgram;
use App\ApiClient\SchedulableProgramList;
use App\ApiClient\SessionPlaceType;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Sessions\AreaRows;
use App\Support\Api\ShownRefusal;
use App\Support\Api\WholeList;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/sessions`: schedule a class of a program one teaches (`createSession`,
 * EVT-11, POR-12, EVT-25), from the form {@see ShowScheduleSession} draws: on the date at the
 * start typed, read in the organization's time zone, with the end typed where the program
 * states no length, in the areas chosen, each with the part it is held for (EVT-25). Schedule anyway sends the same with the double booking allowed.
 * The class is published at once, and the person lands on its roster, which says "Class scheduled" once.
 * A refusal goes back to the form in the server's words, what was typed kept; a second factor not live
 * leads to giving it again and then sends the form. The form carries the key its page drew, so a second
 * press makes no second class (API-4).
 */
final readonly class ScheduleSession
{
    /** The form's name on its page. */
    public const string FORM = 'scheduleClass';

    /** The field Schedule anyway sends, which allows a double booking. */
    public const string DOUBLE_BOOKING = 'allowDoubleBooking';

    /**
     * @param  ApiPool  $pool  Reads the person's programs, page after page.
     * @param  PortalPerson  $person  Who schedules it.
     * @param  OrganizationTime  $time  Reads the date and the times typed.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and the class's roster.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
        private PortalPerson $person,
        private OrganizationTime $time,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.teaching.sessions.new');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $personId = $token->person->id;
        $programs = WholeList::every($this->pool->listPersonSchedulablePrograms($personId), fn (string $cursor): PendingCall => $this->pool->listPersonSchedulablePrograms($personId, $cursor), static fn (SchedulableProgramList $page): array => [$page->items, $page->nextCursor]);
        if ($programs instanceof Refusal) {
            return $this->outcome->refused($request, $programs, 'listPersonSchedulablePrograms', self::FORM, $backTo);
        }
        $program = self::program($programs, FormInput::text($request, 'programId'));
        $body = $this->body($request, $program);
        if ($body instanceof Refusal) {
            return $this->outcome->refused($request, $body, 'createSession', self::FORM, $backTo);
        }
        $made = $this->api->createSession($program->id ?? '', $body, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createSession', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.session', ['sessionId' => $made->id]), 'Class scheduled');
    }

    /**
     * The program chosen, where the person teaches it; null where they do not.
     *
     * @param  list<SchedulableProgram>  $programs  The programs the person teaches.
     * @param  string  $programId  The program chosen.
     */
    private static function program(array $programs, string $programId): ?SchedulableProgram
    {
        foreach ($programs as $program) {
            if ($program->id === $programId) {
                return $program;
            }
        }

        return null;
    }

    /**
     * What the form asks the server, or the fields it cannot send yet, each marked.
     *
     * @param  ?SchedulableProgram  $program  The program chosen; null where none the person teaches was.
     */
    private function body(Request $request, ?SchedulableProgram $program): CreateSessionRequest|Refusal
    {
        $faults = [];
        if ($program === null) {
            $faults['programId'] = 'Choose a class.';
        }
        $date = FormInput::text($request, 'date');
        if ($date === '') {
            $faults['date'] = 'Give the date.';
        }
        $startTime = FormInput::text($request, 'startTime');
        if ($startTime === '') {
            $faults['startsAt'] = 'Give the start time.';
        }
        $endTime = FormInput::text($request, 'endTime');
        $withEnd = $program !== null && $program->lengthSeconds === null;
        if ($withEnd && $endTime === '') {
            $faults['endsAt'] = 'Give the end time.';
        }
        $areas = AreaRows::read($request->input('areas'), 'areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): CreateSessionRequestAreas => new CreateSessionRequestAreas($areaId, $startsAt, $endsAt), $faults);
        if ($areas instanceof ShownRefusal) {
            $faults = [...$faults, ...$areas->fields];
        } elseif ($areas === []) {
            $faults['areas'] = 'Choose an area.';
        }
        $starts = $date === '' || $startTime === '' ? null : $this->time->fromField($date.'T'.$startTime, 'startsAt');
        $ends = ! $withEnd || $date === '' || $endTime === '' ? null : $this->time->fromField($date.'T'.$endTime, 'endsAt');
        foreach ([$starts, $ends] as $read) {
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            }
        }
        if ($faults !== [] || ! $starts instanceof \DateTimeImmutable || $areas instanceof ShownRefusal) {
            return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some fields aren\'t valid. Check them and try again.', 'The frontend did not send the form: a field is empty or not a date or a time.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return new CreateSessionRequest(
            startsAt: $starts,
            place: new CreateSessionRequestPlace(SessionPlaceType::Area),
            endsAt: $ends instanceof \DateTimeImmutable ? $ends : Omitted::Field,
            areas: $areas,
            allowDoubleBooking: FormInput::text($request, self::DOUBLE_BOOKING) === '1' ? true : Omitted::Field,
        );
    }
}
