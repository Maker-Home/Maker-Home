<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\PersonReference;
use App\ApiClient\ProgramInstructor;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SessionInstructor;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What the Instructors card of a session's page draws (docs/design.md EVT-11, CERT-11): the people who
 * teach it, in the order the server answers them, and which of the card's controls the admin may use.
 * The controls are never drawn on a canceled session (`open`), and the page draws each disabled for an admin
 * who may not call `setSessionInstructors`. Add instructor stands in the card's head while fewer than eight
 * are named (`room`), and opens its form in a modal: for a class, a choice among its program's instructors
 * who are not named on it yet ({@see offered()}, read by the form alone); for a session of an Event
 * program, whose hosts are anyone on the roll ({@see fromTheRoll()}), the page that finds a person. A name is a link to the person's page where the admin may call `readPerson` (`links`), and
 * plain words otherwise.
 */
final readonly class SessionInstructorCard
{
    /** The form's name on the session's page, as its refusal names it. */
    public const string FORM = 'instructors';

    /** The most people a session names as its instructors. */
    public const int MOST = 8;

    /** How many of a program's instructors the choice reads: the API's largest page. */
    private const int PAGE = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the admin may do.
     * @param  UrlGenerator  $urls  Each instructor's page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * The card's facts.
     *
     * @param  Session  $session  The session, as readSession answered it.
     * @return array{names: list<SessionInstructor>, open: bool, room: bool, links: array<string, string>, removes: array<int, string>}
     */
    public function of(Session $session): array
    {
        $names = $session->instructors ?? [];
        $open = $session->cancellation === null;
        $room = $open && count($names) < self::MOST;
        $links = [];
        foreach ($names as $instructor) {
            if ($this->access->mayOpenPerson($instructor->id)) {
                $links[$instructor->id] = $this->urls->route('admin.people.show', ['personId' => $instructor->id]);
            }
        }

        return [
            'names' => $names,
            'open' => $open,
            'room' => $room,
            'links' => $links,
            // The forms of Remove, drawn after the session's form, by the instructor's place in the card: none where Remove is drawn disabled.
            'removes' => $open && $this->access->mayCall('setSessionInstructors') ? array_map(static fn (SessionInstructor $instructor): string => $instructor->id, $names) : [],
        ];
    }

    /**
     * What the form that adds an instructor to a class offers ({@see ShowChooseSessionInstructor}): the
     * program's instructors who are not named on the class yet; none where the class has no room, the
     * person may not set its instructors or list its program's, or the list is refused.
     *
     * @param  Session  $session  The class, as readSession answered it.
     * @return list<PersonReference>
     */
    public function offered(Session $session): array
    {
        $names = $session->instructors ?? [];
        if (self::fromTheRoll($session) || $session->cancellation !== null || count($names) >= self::MOST
            || ! $this->access->mayCall('setSessionInstructors') || ! $this->access->mayCall('listProgramInstructors')) {
            return [];
        }
        $programId = $session->program->id;
        $listed = $this->api->listProgramInstructors($programId, null, self::PAGE);
        if ($listed instanceof Refusal) {
            return [];
        }
        $named = array_map(static fn (SessionInstructor $instructor): string => $instructor->id, $names);

        $people = array_map(static fn (ProgramInstructor $row): PersonReference => $row->person, $listed->items);

        return array_values(array_filter($people, static fn (PersonReference $person): bool => ! in_array($person->id, $named, true)));
    }

    /**
     * Whether the session's instructors are found on the whole roll, as the hosts of a session of an Event
     * program are, and not chosen among its program's instructors, as a class's are (docs/design.md EVT-11, CERT-11).
     *
     * @param  Session  $session  The session, as readSession answered it.
     */
    public static function fromTheRoll(Session $session): bool
    {
        return $session->type === ProgramType::Event;
    }

    /**
     * The id of the form an instructor's Remove sends, drawn after the session's form
     * (admin/sessions/instructorForms.blade.php), since the card stands inside that form and a form holds no other.
     *
     * @param  int  $row  The instructor's place in the card, from 0.
     */
    public static function removeFormId(int $row): string
    {
        return 'removeInstructorForm'.$row;
    }
}
