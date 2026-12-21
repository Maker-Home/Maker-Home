<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\ApiClient\RefusalCode;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\TeachingSignatureRequests;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Sessions\RosterLine;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What one person's sheet of a roster draws (<x-feature::sessions.roster.sheet>, docs/design.md POR-12, EVT-9, EVT-24), the
 * page More on their row opens, for any page that takes attendance: the line of their marks and each act on
 * them, by their state at the session, in sections the sheet heads (Attendance, Sign, Completion,
 * Registration). The row's one button stands on the sheet too, in its section: Check in for a person not here
 * yet, Show code for one waiting to sign, Mark completed for one here where the page marks completion. Not here yet: No-show, or Undo no-show once marked. Arrived
 * and not checked in, waiting to sign or with nothing left: Undo arrival, which takes it back. Here: "Guests here" with Fewer and More where they
 * bring guests and the count may still change, Late and Left early, each drawn pressed while set and
 * sending the value it would change to, and Undo check-in; and, where the page marks completion, Did not
 * complete, which opens its form in the same dialog, or its Undo once marked, with the note under the line
 * and the note of an earlier class of the program the person did not complete (EVT-10). For a person waiting, above Undo, Email the link,
 * where the page gives where it sends ({@see self::email()}). Every act is one of the forms the row's marks
 * always posted to ({@see RosterActions}), at the addresses the page gives; this works nothing out of the
 * server's rules. Where the page says the person may not take the attendance, each act and each step of
 * the guests is drawn disabled with the kit's sentence (`permitted` false), in place of being left out
 * (docs/codingStandards.md, Pages). A refusal of one of them comes back to the sheet, in the server's words; a
 * Check in answered as too early (EVT-9) comes back as the server's question, which the sheet asks as the kit's
 * confirm, Check in anyway or Cancel, in place of a refusal.
 *
 * The page of a real roster ({@see self::page()}) reads the roster as the roster does, and
 * is drawn in the layout of the roster it was opened from, by the view sessions/rosterPerson.
 */
final readonly class RosterSheet
{
    /** The page's title where the roster cannot be read. */
    public const string TITLE = 'Roster';

    /**
     * @param  OrganizationTime  $organization  The time zone the time of a check-in is written in.
     * @param  RosterReader  $roster  The roster.
     * @param  Session  $sessionStore  A refusal of one of the sheet's acts.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private OrganizationTime $organization,
        private RosterReader $roster,
        private Session $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The page of one person's sheet on a real roster.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     * @param  \Closure(RosterLine): array{checkIn: ?string, noShow: string, guestsChange: bool, email?: ?array{action: string, keyFor: \Closure(string): string, codeAt: \Closure(?string): string, permitted: bool}, completion?: ?string, completionForm?: ?string, notCompleted?: ?string, messages?: ?string, arrive?: ?array{action: string, key: string}}  $addresses  Where the person's acts send, by their line, with Email the link where the page offers it, the key each of its forms carries, by the form's name, and the page of the person's code to sign Show code opens; where the page marks completion, the address Mark completed and Undo of Did not complete send to, the form that names the certifications where the class grants several, and the form of Did not complete; where the page offers it, the thread of messages with the person's side (EVT-46); and where the page offers it, Check in, with its key; a check-in from the sheet answered as too early gives Check in the server's question (`early`), which the sheet asks as the kit's confirm.
     * @param  bool  $editable  Whether the marks can still be changed.
     * @param  string  $back  The roster.
     * @param  string  $layout  The layout of the roster it was opened from.
     * @param  bool  $permitted  Whether the person may take the attendance; where not, each act is drawn disabled.
     * @param  ?string  $option  Where Change option leads, for a session of several options whose attendance is not submitted (EVT-44); null where it is not offered.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the session.
     */
    public function page(string $sessionId, string $registrationId, \Closure $addresses, bool $editable, string $back, string $layout, bool $permitted = true, ?string $option = null): Response
    {
        $lines = $this->roster->lines($sessionId);
        $readRefused = $lines instanceof ShownRefusal ? $lines : null;
        $line = null;
        foreach (is_array($lines) ? $lines : [] as $candidate) {
            if ($candidate->registrationId === $registrationId) {
                $line = $candidate;
            }
        }
        if ($readRefused === null && $line === null) {
            throw new NotFoundHttpException('The roster has no such registration.');
        }
        $faults = FormFaults::fromSession($this->sessionStore);
        $emailed = TeachingSignatureRequests::emailDocumentOf($faults->form, $registrationId) === null ? null : $faults->refusal;
        $refusal = $faults->refusalFor(RosterActions::form('checkIn', $registrationId)) ?? $faults->refusalFor(RosterActions::form('noShow', $registrationId))
            ?? ($emailed !== null && ! $emailed->concerns(TeachingSignatureRequests::EMAIL) ? $emailed : null);
        // A check-in pressed here too early (EVT-9) is asked again in the sheet as the kit's confirm, in the server's words, and not drawn as a refusal.
        $early = $refusal !== null && $refusal->knownCode() === RefusalCode::TooEarly && $faults->refusalFor(RosterActions::form('checkIn', $registrationId)) !== null ? $refusal->message : null;
        $refusal = $early === null ? $refusal : null;
        $at = $line === null ? null : $addresses($line);
        $email = $at['email'] ?? null;

        return new Response($this->views->make('sessions.rosterPerson', [
            'layout' => $layout,
            'title' => $line->name ?? self::TITLE,
            'back' => $back,
            'readRefused' => $readRefused,
            'sheet' => $line === null || $at === null ? null : [
                ...$this->of($line, $at['checkIn'], $at['noShow'], $editable, $at['guestsChange'], $back, $refusal, $permitted, $at['completion'] ?? null, $at['notCompleted'] ?? null),
                'email' => $email === null ? null : $this->email($line, $email['action'], $email['keyFor'], $email['permitted'], $faults),
                'codes' => $email === null || ! $editable ? null : self::codes($line, $email['codeAt'], $email['permitted']),
                'arrive' => $editable && $line->checkedInAt === null && ! $line->waiting() && isset($at['arrive']) ? [...$at['arrive'], 'permitted' => $permitted, 'early' => $early] : null,
                'complete' => $editable && $line->checkedInAt !== null && ! $line->completed && ($at['completion'] ?? null) !== null
                    ? ['action' => $at['completion'], 'form' => $at['completionForm'] ?? null, 'etag' => $line->registrationTag, 'tagForm' => RosterActions::form('completion', $line->registrationId), 'permitted' => $permitted]
                    : null,
                'option' => $option,
                'messages' => $at['messages'] ?? null,
                'messageCount' => $line->messageCount ?? 0,
            ],
        ])->render());
    }

    /**
     * The sheet of one person.
     *
     * @param  RosterLine  $line  The person.
     * @param  ?string  $checkIn  The address of their check-in, which Late, Left early,
     *                            the guests and each Undo of it send to; null where they have none.
     * @param  string  $noShow  The address No-show and Undo no-show send to.
     * @param  bool  $editable  Whether the marks can still be changed; where not, the sheet has no act.
     * @param  bool  $guestsChange  Whether how many guests came may still change.
     * @param  string  $back  The roster.
     * @param  ?ShownRefusal  $refusal  A refusal of one of its acts, in the server's words.
     * @param  bool  $permitted  Whether the person may take the attendance; where not, each act and each step of the guests is drawn disabled.
     * @param  ?string  $completion  The address of the person's mark of completion, which Undo of Did not complete sends to; null where the page does not mark completion.
     * @param  ?string  $notCompletedForm  The form of Did not complete, offered for a person here who is not so marked; null where the page does not mark completion.
     * @return array{name: string, line: string, notes: list<string>, acts: list<array{words: string, action: string, method: string, fields: array<string, string>, testid: string, section: string, permitted: bool, pair?: bool, pressed?: bool, etag?: ?string, tagForm?: string}>, guests: ?array{present: int, of: int, action: string, permitted: bool, etag: ?string, tagForm: string}, back: string, refusal: ?ShownRefusal, notCompleted: ?array{href: string, permitted: bool}} Each act on the check-in, and the guests, with its version tag and the name its refusal gives the form ({@see RecordTags::forForm()}); the notes of Did not complete under the line; and Did not complete, a link to its form.
     */
    public function of(RosterLine $line, ?string $checkIn, string $noShow, bool $editable, bool $guestsChange, string $back, ?ShownRefusal $refusal = null, bool $permitted = true, ?string $completion = null, ?string $notCompletedForm = null): array
    {
        $here = $line->checkedInAt !== null;
        $waiting = ! $here && $line->arrived;
        $acts = [];
        $checkInForm = RosterActions::form('checkIn', $line->registrationId);
        if ($editable && $here && $checkIn !== null) {
            $acts[] = ['words' => 'Late', 'action' => $checkIn, 'method' => 'PATCH', 'fields' => [RosterActions::LATE => $line->late ? '0' : '1'], 'testid' => 'Late', 'section' => 'attendance', 'pair' => true, 'pressed' => $line->late, 'permitted' => $permitted, 'etag' => $line->checkInTag, 'tagForm' => $checkInForm];
            $acts[] = ['words' => 'Left early', 'action' => $checkIn, 'method' => 'PATCH', 'fields' => [RosterActions::LEFT_EARLY => $line->leftEarly ? '0' : '1'], 'testid' => 'LeftEarly', 'section' => 'attendance', 'pair' => true, 'pressed' => $line->leftEarly, 'permitted' => $permitted, 'etag' => $line->checkInTag, 'tagForm' => $checkInForm];
            $acts[] = ['words' => 'Undo check-in', 'action' => $checkIn, 'method' => 'DELETE', 'fields' => [], 'testid' => 'UndoCheckIn', 'section' => 'attendance', 'permitted' => $permitted, 'etag' => $line->checkInTag, 'tagForm' => $checkInForm];
        } elseif ($editable && $waiting && $checkIn !== null) {
            $acts[] = ['words' => 'Undo arrival', 'action' => $checkIn, 'method' => 'DELETE', 'fields' => [], 'testid' => 'Undo', 'section' => 'attendance', 'permitted' => $permitted, 'etag' => $line->checkInTag, 'tagForm' => $checkInForm];
        } elseif ($editable && ! $here && ! $waiting) {
            $acts[] = $line->noShow
                ? ['words' => 'Undo no-show', 'action' => $noShow, 'method' => 'DELETE', 'fields' => [], 'testid' => 'UndoNoShow', 'section' => 'attendance', 'permitted' => $permitted]
                : ['words' => 'No-show', 'action' => $noShow, 'method' => 'PUT', 'fields' => [], 'testid' => 'NoShow', 'section' => 'attendance', 'permitted' => $permitted];
        }
        // Did not complete (EVT-10): its form for a person here not so marked, its Undo for one who is.
        $marksCompletion = $editable && $here && $completion !== null;
        if ($marksCompletion && $line->notCompletedAt !== null) {
            $acts[] = ['words' => 'Undo Did not complete', 'action' => $completion, 'method' => 'DELETE', 'fields' => [RosterActions::UNDOING => RosterActions::UNDOING_NOT_COMPLETED], 'testid' => 'UndoNotCompleted', 'section' => 'completion', 'permitted' => $permitted, 'etag' => $line->registrationTag, 'tagForm' => RosterActions::form('completion', $line->registrationId)];
        }
        $notCompleted = $marksCompletion && $line->notCompletedAt === null && $notCompletedForm !== null ? ['href' => $notCompletedForm, 'permitted' => $permitted] : null;
        $guests = $editable && $here && $checkIn !== null && $guestsChange && $line->guests > 0
            ? ['present' => max(0, min($line->guests, $line->guestsPresent ?? $line->guests)), 'of' => $line->guests, 'action' => $checkIn, 'permitted' => $permitted, 'etag' => $line->checkInTag, 'tagForm' => $checkInForm]
            : null;

        return ['name' => $line->name, 'line' => $this->line($line), 'notes' => $this->notes($line), 'acts' => $acts, 'guests' => $guests, 'back' => $back, 'refusal' => $refusal, 'notCompleted' => $notCompleted];
    }

    /**
     * The notes of Did not complete under the line (EVT-10), each where the server gives it: this class's,
     * "Did not complete {day}: {note}", and the latest earlier class's of the program, "Did not complete
     * {class}, {day}: {note}", for whoever teaches them now.
     *
     * @param  RosterLine  $line  The person.
     * @return list<string>
     */
    private function notes(RosterLine $line): array
    {
        $zone = $this->organization->zone();
        $notes = [];
        if ($line->notCompletedAt !== null && $line->completionNote !== null) {
            $notes[] = 'Did not complete '.$line->notCompletedAt->setTimezone($zone)->format('D j M').': '.$line->completionNote;
        }
        $before = $line->notCompletedBefore;
        if ($before !== null) {
            $notes[] = 'Did not complete '.$before->session->name.', '.$before->endsAt->setTimezone($zone)->format('D j M Y').': '.$before->note;
        }

        return $notes;
    }

    /**
     * Email the link on the sheet of a person waiting to sign: where Send sends, the address on record in
     * part, whether a parent or guardian on record gets it, whether the person may send it, each document
     * left to sign, which the link asks ({@see RosterLine::signs()}), each with the key of its own form
     * (one form and one Send for each where more than one is left, {@see TeachingSignatureRequests::emailForm()}),
     * the key of the one form where none or one is left, and, after a refusal of one of these forms that
     * names the address, the server's words for it with what was typed and the document of the form it
     * answered (`faulted`, null for the form that names none). Null for a person not waiting.
     *
     * @param  RosterLine  $line  The person.
     * @param  string  $action  Where Send sends.
     * @param  \Closure(string): string  $keyFor  The key a form carries, by the form's name.
     * @param  bool  $permitted  Whether the person may take the class's attendance.
     * @param  FormFaults  $faults  What the last form left.
     * @return ?array{action: string, key: string, hint: ?string, guardian: bool, permitted: bool, fault: ?string, typed: string, faulted: ?string, documents: list<array{documentId: string, title: string, key: string}>}
     */
    public function email(RosterLine $line, string $action, \Closure $keyFor, bool $permitted, FormFaults $faults): ?array
    {
        if (! $line->waiting() || $line->checkInId === null) {
            return null;
        }
        $signs = $line->signs();
        $faulted = TeachingSignatureRequests::emailDocumentOf($faults->form, $line->registrationId);
        $refusal = $faulted === null ? null : $faults->refusal;
        $old = $this->sessionStore->get('_old_input');
        $typed = $refusal !== null && is_array($old) && is_string($old[TeachingSignatureRequests::EMAIL] ?? null) ? $old[TeachingSignatureRequests::EMAIL] : '';
        $fault = null;
        if ($refusal !== null && $refusal->concerns(TeachingSignatureRequests::EMAIL)) {
            $fault = $refusal->fields[TeachingSignatureRequests::EMAIL] !== '' ? $refusal->fields[TeachingSignatureRequests::EMAIL] : $refusal->message;
        }

        return [
            'action' => $action, 'key' => $keyFor(TeachingSignatureRequests::emailForm($line->registrationId, $signs[0]['documentId'] ?? null)),
            'hint' => $line->emailHint, 'guardian' => $line->guardianOnRecord,
            'permitted' => $permitted, 'fault' => $fault, 'typed' => $typed, 'faulted' => $faulted === '' ? null : $faulted,
            'documents' => array_map(static fn (array $sign): array => [...$sign, 'key' => $keyFor(TeachingSignatureRequests::emailForm($line->registrationId, $sign['documentId']))], $signs),
        ];
    }

    /**
     * Show code on the sheet of a person waiting to sign, as their row draws it: one link to the page of their
     * code to sign, or one for each document where more than one is left, each with its document and its title,
     * and whether the person may ask it. Null for a person not waiting.
     *
     * @param  RosterLine  $line  The person.
     * @param  \Closure(?string): string  $codeAt  The page of the person's code to sign, asking a document where one is named.
     * @param  bool  $permitted  Whether the person may take the class's attendance.
     * @return ?array{permitted: bool, forms: list<array{documentId: ?string, words: string, href: string}>}
     */
    public static function codes(RosterLine $line, \Closure $codeAt, bool $permitted): ?array
    {
        if (! $line->waiting() || $line->checkInId === null) {
            return null;
        }
        $signs = $line->signs();
        $forms = count($signs) > 1
            ? array_map(static fn (array $sign): array => ['documentId' => $sign['documentId'], 'words' => 'Code: '.$sign['title'], 'href' => $codeAt($sign['documentId'])], $signs)
            : [['documentId' => $signs[0]['documentId'] ?? null, 'words' => 'Show code', 'href' => $codeAt($signs[0]['documentId'] ?? null)]];

        return ['permitted' => $permitted, 'forms' => $forms];
    }

    /**
     * The line of a person's marks under their name: where they stand at the session, and Completed, or Did
     * not complete where its note is not given, which says it otherwise ({@see self::notes()}). A
     * person waiting reads what is left ({@see RosterLine::waitingLine()}); one who arrived with nothing
     * left is not here yet, until a second Check in checks them in.
     *
     * @param  RosterLine  $line  The person.
     */
    private function line(RosterLine $line): string
    {
        $said = match (true) {
            $line->checkedInAt !== null => 'Checked in '.$line->checkedInAt->setTimezone($this->organization->zone())->format('g:i').'.',
            $line->waiting() => $line->waitingLine().'.',
            $line->noShow => 'No-show.',
            default => 'Not here yet.',
        };
        $marks = array_keys(array_filter(['Late.' => $line->late, 'Left early.' => $line->leftEarly, 'Completed.' => $line->completed, 'Did not complete.' => $line->notCompletedAt !== null && $line->completionNote === null]));

        return implode(' ', [$said, ...($line->checkedInAt !== null ? $marks : array_diff($marks, ['Late.', 'Left early.']))]);
    }
}
