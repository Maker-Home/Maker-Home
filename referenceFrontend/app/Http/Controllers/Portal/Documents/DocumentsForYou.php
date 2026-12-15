<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Documents;

use App\ApiClient\DocumentSummary;
use App\ApiClient\ProgramLink;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationState;
use App\ApiClient\SessionLink;
use App\Services\Admin\OrganizationTime;
use App\Services\Sessions\SessionDocumentsToSign;
use App\Support\Admin\MembershipWords;

/**
 * What the person's registrations give the Documents page (docs/design.md POR-15, CNT-7, EVT-11), from one
 * page of `listPersonRegistrations` as the server answers it to them, and nothing else:
 *
 * - **A card for each program** the person registered for, by the registration's `program`: the program's
 *   documents, each once however many classes of the program the person took, in the order the newest
 *   class gives them, with the page that signs each one the server names as still theirs to sign; then,
 *   for each of those classes whose `links` the server gives with something in them, newest first, its
 *   links under "From your class, {day}". The cards are in the order of each program's newest class. A
 *   program whose classes gave neither is not drawn.
 * - **The sessions** (no program) whose `links` hold something, newest first, each by its name and day.
 *
 * A canceled registration gives nothing: the person did not take that class. A search term narrows both to
 * what has it in its title, without regard to case; a program or a session whose own name has it is kept
 * whole. Nothing is counted or decided here that the server did not answer.
 */
final readonly class DocumentsForYou
{
    /**
     * @param  OrganizationTime  $organization  The time zone a class's day is shown in.
     * @param  SessionDocumentsToSign  $toSign  The page that signs each document still to sign.
     */
    public function __construct(
        private OrganizationTime $organization,
        private SessionDocumentsToSign $toSign,
    ) {}

    /**
     * The program cards and the sessions of a page of registrations, narrowed by a term where one is given.
     *
     * @param  list<Registration>  $registrations  The person's registrations, as the server listed them.
     * @param  string  $term  What to narrow to; empty for everything.
     * @return array{programs: list<array{id: string, name: string, documents: list<DocumentSummary>, programLinks: list<ProgramLink>, toSign: list<array{documentId: string, href: string}>, classes: list<array{heading: string, links: list<SessionLink>}>}>, sessions: list<array{heading: string, links: list<SessionLink>}>}
     */
    public function of(array $registrations, string $term): array
    {
        $programs = [];
        $sessions = [];
        foreach (self::newestFirst($registrations) as $registration) {
            $links = $registration->links ?? [];
            if ($registration->program === null) {
                if ($links !== []) {
                    $sessions[] = ['heading' => $this->heading($registration->session->name, $registration), 'title' => $registration->session->name, 'links' => $links];
                }

                continue;
            }
            $id = $registration->program->id;
            $programs[$id] ??= ['id' => $id, 'name' => $registration->program->name, 'documents' => [], 'programLinks' => [], 'toSign' => [], 'classes' => []];
            foreach ($registration->documents ?? [] as $document) {
                $programs[$id]['documents'][$document->id] ??= $document;
            }
            $programLinks = $registration->programLinks ?? [];
            if ($programs[$id]['programLinks'] === [] && $programLinks !== []) {
                $programs[$id]['programLinks'] = $programLinks;
            }
            $signs = $this->toSign->ofRegistration($registration, null);
            foreach ($registration->toSign ?? [] as $index => $sign) {
                if (isset($signs[$index])) {
                    $programs[$id]['toSign'][$sign->documentId] ??= ['documentId' => $sign->documentId, 'href' => $signs[$index]['href']];
                }
            }
            if ($links !== []) {
                $programs[$id]['classes'][] = ['heading' => $this->heading('From your class', $registration), 'links' => $links];
            }
        }

        $cards = [];
        foreach ($programs as $program) {
            $whole = self::has($program['name'], $term);
            $documents = array_values(array_filter($program['documents'], static fn (DocumentSummary $document): bool => $whole || self::has($document->title, $term)));
            $classes = [];
            foreach ($program['classes'] as $class) {
                $kept = self::links($class['links'], $whole, $term);
                if ($kept !== []) {
                    $classes[] = ['heading' => $class['heading'], 'links' => $kept];
                }
            }
            $programLinks = self::links($program['programLinks'], $whole, $term);
            if ($documents !== [] || $programLinks !== [] || $classes !== []) {
                $cards[] = ['id' => $program['id'], 'name' => $program['name'], 'documents' => $documents, 'programLinks' => $programLinks, 'toSign' => array_values($program['toSign']), 'classes' => $classes];
            }
        }
        $general = [];
        foreach ($sessions as $session) {
            $kept = self::links($session['links'], self::has($session['title'], $term), $term);
            if ($kept !== []) {
                $general[] = ['heading' => $session['heading'], 'links' => $kept];
            }
        }

        return ['programs' => $cards, 'sessions' => $general];
    }

    /**
     * How many documents and links a page of registrations gives, each program's document once, before any
     * term narrows them: what decides whether the page offers its search.
     *
     * @param  list<Registration>  $registrations  The person's registrations, as the server listed them.
     */
    public function count(array $registrations): int
    {
        $shown = $this->of($registrations, '');
        $count = 0;
        foreach ($shown['programs'] as $program) {
            $count += count($program['documents']);
            foreach ($program['classes'] as $class) {
                $count += count($class['links']);
            }
        }
        foreach ($shown['sessions'] as $session) {
            $count += count($session['links']);
        }

        return $count;
    }

    /**
     * Whether a title has the term in it, without regard to case; every title has the empty term.
     *
     * @param  string  $title  The title.
     * @param  string  $term  The term.
     */
    public static function has(string $title, string $term): bool
    {
        return $term === '' || mb_stripos($title, $term) !== false;
    }

    /**
     * The links a term keeps: all of them where their class or session is kept whole.
     *
     * @template T of SessionLink|ProgramLink
     *
     * @param  list<T>  $links  The links.
     * @param  bool  $whole  Whether all are kept.
     * @param  string  $term  The term.
     * @return list<T>
     */
    private static function links(array $links, bool $whole, string $term): array
    {
        return array_values(array_filter($links, static fn (SessionLink|ProgramLink $link): bool => $whole || self::has($link->title, $term)));
    }

    /**
     * The registrations the person took, the newest class first: those not canceled, by when each class
     * starts.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return list<Registration>
     */
    private static function newestFirst(array $registrations): array
    {
        $taken = array_values(array_filter($registrations, static fn (Registration $registration): bool => $registration->state !== RegistrationState::Canceled));
        usort($taken, static fn (Registration $one, Registration $other): int => $other->sessionStartsAt <=> $one->sessionStartsAt);

        return $taken;
    }

    /**
     * A heading with the day the registration's class starts, in the organization's time zone: "From your
     * class, 21 Nov 2026".
     *
     * @param  string  $words  What comes before the day.
     * @param  Registration  $registration  The registration.
     */
    private function heading(string $words, Registration $registration): string
    {
        return $words.', '.MembershipWords::day($registration->sessionStartsAt->setTimezone($this->organization->zone())->format('Y-m-d'));
    }
}
