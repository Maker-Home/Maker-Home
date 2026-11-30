<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Documents;

use App\ApiClient\DocumentSummary;
use App\ApiClient\EventLink;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationState;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\EventToSign;
use App\Support\Admin\MembershipWords;

/**
 * What the person's registrations give the Documents page (docs/design.md POR-15, CNT-7, EVT-11), from one
 * page of `listPersonEventRegistrations` as the server answers it to them, and nothing else:
 *
 * - **A card for each course** the person registered for, by the registration's `course`: the course's
 *   documents, each once however many classes of the course the person took, in the order the newest
 *   class gives them, with the page that signs each one the server names as still theirs to sign; then,
 *   for each of those classes whose `links` the server gives with something in them, newest first, its
 *   links under "From your class, {day}". The cards are in the order of each course's newest class. A
 *   course whose classes gave neither is not drawn.
 * - **The general events** (no course) whose `links` hold something, newest first, each by its name and day.
 *
 * A canceled registration gives nothing: the person did not take that class. A search term narrows both to
 * what has it in its title, without regard to case; a course or an event whose own name has it is kept
 * whole. Nothing is counted or decided here that the server did not answer.
 */
final readonly class DocumentsForYou
{
    /**
     * @param  OrganizationTime  $organization  The time zone a class's day is shown in.
     * @param  EventToSign  $toSign  The page that signs each document still to sign.
     */
    public function __construct(
        private OrganizationTime $organization,
        private EventToSign $toSign,
    ) {}

    /**
     * The course cards and the general events of a page of registrations, narrowed by a term where one is given.
     *
     * @param  list<Registration>  $registrations  The person's registrations, as the server listed them.
     * @param  string  $term  What to narrow to; empty for everything.
     * @return array{courses: list<array{id: string, name: string, documents: list<DocumentSummary>, toSign: list<array{documentId: string, href: string}>, classes: list<array{heading: string, links: list<EventLink>}>}>, events: list<array{heading: string, links: list<EventLink>}>}
     */
    public function of(array $registrations, string $term): array
    {
        $courses = [];
        $events = [];
        foreach (self::newestFirst($registrations) as $registration) {
            $links = $registration->links ?? [];
            if ($registration->course === null) {
                if ($links !== []) {
                    $events[] = ['heading' => $this->heading($registration->event->name, $registration), 'title' => $registration->event->name, 'links' => $links];
                }

                continue;
            }
            $id = $registration->course->id;
            $courses[$id] ??= ['id' => $id, 'name' => $registration->course->name, 'documents' => [], 'toSign' => [], 'classes' => []];
            foreach ($registration->documents ?? [] as $document) {
                $courses[$id]['documents'][$document->id] ??= $document;
            }
            $signs = $this->toSign->ofRegistration($registration, null);
            foreach ($registration->toSign ?? [] as $index => $sign) {
                if (isset($signs[$index])) {
                    $courses[$id]['toSign'][$sign->documentId] ??= ['documentId' => $sign->documentId, 'href' => $signs[$index]['href']];
                }
            }
            if ($links !== []) {
                $courses[$id]['classes'][] = ['heading' => $this->heading('From your class', $registration), 'links' => $links];
            }
        }

        $cards = [];
        foreach ($courses as $course) {
            $whole = self::has($course['name'], $term);
            $documents = array_values(array_filter($course['documents'], static fn (DocumentSummary $document): bool => $whole || self::has($document->title, $term)));
            $classes = [];
            foreach ($course['classes'] as $class) {
                $kept = self::links($class['links'], $whole, $term);
                if ($kept !== []) {
                    $classes[] = ['heading' => $class['heading'], 'links' => $kept];
                }
            }
            if ($documents !== [] || $classes !== []) {
                $cards[] = ['id' => $course['id'], 'name' => $course['name'], 'documents' => $documents, 'toSign' => array_values($course['toSign']), 'classes' => $classes];
            }
        }
        $general = [];
        foreach ($events as $event) {
            $kept = self::links($event['links'], self::has($event['title'], $term), $term);
            if ($kept !== []) {
                $general[] = ['heading' => $event['heading'], 'links' => $kept];
            }
        }

        return ['courses' => $cards, 'events' => $general];
    }

    /**
     * How many documents and links a page of registrations gives, each course's document once, before any
     * term narrows them: what decides whether the page offers its search.
     *
     * @param  list<Registration>  $registrations  The person's registrations, as the server listed them.
     */
    public function count(array $registrations): int
    {
        $shown = $this->of($registrations, '');
        $count = 0;
        foreach ($shown['courses'] as $course) {
            $count += count($course['documents']);
            foreach ($course['classes'] as $class) {
                $count += count($class['links']);
            }
        }
        foreach ($shown['events'] as $event) {
            $count += count($event['links']);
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
     * The links a term keeps: all of them where their class or event is kept whole.
     *
     * @param  list<EventLink>  $links  The links.
     * @param  bool  $whole  Whether all are kept.
     * @param  string  $term  The term.
     * @return list<EventLink>
     */
    private static function links(array $links, bool $whole, string $term): array
    {
        return array_values(array_filter($links, static fn (EventLink $link): bool => $whole || self::has($link->title, $term)));
    }

    /**
     * The registrations the person took, the newest class first: those not canceled, by when each class
     * starts, or when it was made where its class has no meeting yet.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return list<Registration>
     */
    private static function newestFirst(array $registrations): array
    {
        $taken = array_values(array_filter($registrations, static fn (Registration $registration): bool => $registration->state !== RegistrationState::Canceled));
        usort($taken, static fn (Registration $one, Registration $other): int => ($other->eventStartsAt ?? $other->createdAt) <=> ($one->eventStartsAt ?? $one->createdAt));

        return $taken;
    }

    /**
     * A heading with the day the registration's class starts, in the organization's time zone: "From your
     * class, 21 Nov 2026"; the words alone for a class with no meeting.
     *
     * @param  string  $words  What comes before the day.
     * @param  Registration  $registration  The registration.
     */
    private function heading(string $words, Registration $registration): string
    {
        return $registration->eventStartsAt === null
            ? $words
            : $words.', '.MembershipWords::day($registration->eventStartsAt->setTimezone($this->organization->zone())->format('Y-m-d'));
    }
}
