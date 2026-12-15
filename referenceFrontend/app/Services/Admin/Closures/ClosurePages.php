<?php

declare(strict_types=1);

namespace App\Services\Admin\Closures;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ApiPool;
use App\ApiClient\ClosureSessionAction;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Session;
use App\ApiClient\SessionState;
use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Http\Controllers\Admin\Announcements\AnnouncementWords;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\Announcements\AnnouncementTransports;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Closures\ClosureDraft;
use App\Support\Admin\Closures\ClosureWords;
use App\Support\Admin\Closures\PeriodSession;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The three pages that declare a closure (docs/design.md EVT-27), each an ordinary form that sends what
 * the pages before it took as hidden fields: the period, with the reason; the sessions of the period, each
 * with its choice, and under them the closure's announcement, filled from the period and the reason where
 * nothing was typed yet; and the check before it is done, which carries the idempotency key. Each is
 * drawn in the answer to the form before it, and drawn again, in place, with a refusal: the period's page
 * for a time that cannot be read or a refusal that names the period, the sessions' page for one that names
 * a session, by its title, or the announcement, and the check for any other. So nothing the pages took is
 * kept in the session, nor put in an address.
 */
final readonly class ClosurePages
{
    /** The form's name, which its refusal names. */
    public const string FORM = 'declareClosure';

    /** What a refusal puts before each field of the announcement it names. */
    public const string ANNOUNCEMENT = 'announcement.';

    /** The announcement's fields the sessions' page marks itself where a refusal names them. */
    public const array ANNOUNCEMENT_FIELDS = [self::ANNOUNCEMENT.'title', self::ANNOUNCEMENT.'body', self::ANNOUNCEMENT.AnnouncementInput::WEBSITE];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PeriodSessions  $periodEvents  The sessions of the period.
     * @param  OrganizationTime  $time  Reads the period as typed.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  Factory  $views  Blade.
     * @param  AdminResponses  $responses  Whether the person's role reads every session, which the period's sessions are listed for.
     * @param  AnnouncementTransports  $transports  The transports, for the announcement's ticks.
     * @param  ClosurePermission  $permission  Whether the person may declare it.
     */
    public function __construct(
        private ApiPool $pool,
        private PeriodSessions $periodEvents,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private AdminResponses $responses,
        private AnnouncementTransports $transports,
        private ClosurePermission $permission,
    ) {}

    /**
     * The period's page.
     *
     * @param  ClosureDraft  $draft  What it shows in its fields.
     * @param  ?ShownRefusal  $refusal  The refusal it shows, or none.
     */
    public function period(ClosureDraft $draft, ?ShownRefusal $refusal = null): Response
    {
        return $this->draw('admin.closures.period', ['draft' => $draft], $refusal);
    }

    /**
     * The sessions' page, every row set to one choice where a set-all button was pressed, with the
     * announcement's card under the sessions; the period's page where the period cannot be read or the
     * sessions cannot be listed. An announcement whose title and body are both empty is filled: its title
     * with the period, its body with the reason, shown to everyone on the website.
     *
     * @param  ClosureDraft  $draft  What the pages took.
     * @param  ?string  $all  The choice every row is set to; null to keep each as sent.
     * @param  ?ShownRefusal  $refusal  The refusal it shows, or none.
     */
    public function sessions(ClosureDraft $draft, ?string $all = null, ?ShownRefusal $refusal = null): Response
    {
        $sessions = $this->eventsOf($draft);
        if ($sessions instanceof ShownRefusal) {
            return $this->period($draft, $sessions);
        }
        $draft = $draft->onlyFor(array_map(static fn (PeriodSession $session): string => $session->id(), $sessions));
        $period = $this->moments($draft);
        if ($draft->announcementEmpty() && is_array($period)) {
            $draft = $draft->withAnnouncement(AnnouncementInput::fresh(ClosureWords::closedTitle($this->time->show($period[0]), $this->time->show($period[1])), $draft->reason, AnnouncementWebsiteVisibility::Everyone));
        }
        if ($all !== null) {
            $draft = $draft->withAll(array_values(array_map(
                static fn (PeriodSession $session): string => $session->id(),
                array_filter($sessions, static fn (PeriodSession $session): bool => $all !== ClosureSessionAction::AskInstructor->value || $session->hasInstructor()),
            )), $all);
        }

        $transports = $this->transports->read();

        return $this->draw('admin.closures.sessions', [
            'draft' => $draft,
            'sessions' => $sessions,
            'transports' => is_array($transports) ? $transports : [],
            'transportsRefused' => is_array($transports) ? null : $transports,
        ], $refusal);
    }

    /**
     * The check before the closure is declared; the period's page where the period cannot be read or the
     * sessions cannot be listed.
     *
     * @param  ClosureDraft  $draft  What the pages took.
     * @param  string  $idempotencyKey  The key its form carries.
     * @param  ?ShownRefusal  $refusal  The refusal it shows, or none.
     */
    public function review(ClosureDraft $draft, string $idempotencyKey, ?ShownRefusal $refusal = null): Response
    {
        $sessions = $this->eventsOf($draft);
        if ($sessions instanceof ShownRefusal) {
            return $this->period($draft, $sessions);
        }
        $draft = $draft->onlyFor(array_map(static fn (PeriodSession $session): string => $session->id(), $sessions));
        $canceled = 0;
        $registrations = 0;
        $asked = 0;
        foreach ($sessions as $session) {
            $choice = $draft->choiceFor($session->id());
            if ($choice === ClosureSessionAction::Cancel->value) {
                $canceled++;
                $registrations += $session->registered() ?? 0;
            } elseif ($choice === ClosureSessionAction::AskInstructor->value) {
                $asked++;
            }
        }
        $period = $this->moments($draft);

        return $this->draw('admin.closures.review', [
            'draft' => $draft,
            'startsAt' => is_array($period) ? $period[0] : null,
            'endsAt' => is_array($period) ? $period[1] : null,
            'canceled' => $canceled,
            'registrations' => $registrations,
            'asked' => $asked,
            'announcementLines' => AnnouncementWords::confirmLines($draft->announcement, null, $this->time->show(is_array($period) ? $period[1] : null)),
            'declareRefused' => $this->permission->refused('declareClosure'),
            'idempotencyKey' => $idempotencyKey,
        ], $refusal);
    }

    /**
     * The page a refusal of the declaration is shown on: the sessions' page for one that names a session,
     * which it names by its title, or the announcement, marked on its title, body or website choice and
     * any other field of it said above; the period's page for one that names the period; and the check for
     * any other, whose form keeps its key after a refusal that keeps one ({@see IdempotencyKeys::keepsKey()}).
     *
     * @param  ClosureDraft  $draft  What was sent.
     * @param  list<string>  $sentEventIds  The sessions sent, in the order sent, which the refusal names by place.
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  string  $idempotencyKey  The key that was sent.
     * @param  string  $newKey  A new key, for a refusal after which the key is not kept.
     */
    public function refused(ClosureDraft $draft, array $sentEventIds, ShownRefusal $refusal, string $idempotencyKey, string $newKey): Response
    {
        $named = [];
        foreach ($refusal->fields as $field => $message) {
            if (preg_match('/^sessions\.(\d+)\./', $field, $place) === 1) {
                $sessionId = $sentEventIds[(int) $place[1]] ?? null;
                $named[$sessionId === null ? $field : ClosureDraft::CHOICES.'.'.$sessionId] = ($sessionId === null ? '' : $this->titleOf($sessionId).': ').$message;
            }
        }
        if ($named !== []) {
            return $this->sessions($draft, null, new ShownRefusal($refusal->code, $refusal->message, $named, $refusal->permission));
        }
        foreach (array_keys($refusal->fields) as $field) {
            if (str_starts_with($field, self::ANNOUNCEMENT)) {
                return $this->sessions($draft, null, $refusal);
            }
        }
        foreach (ClosureDraft::PERIOD_FIELDS as $field) {
            if ($refusal->concerns($field)) {
                return $this->period($draft, $refusal);
            }
        }

        return $this->review($draft, IdempotencyKeys::keepsKey($refusal->knownCode()) ? $idempotencyKey : $newKey, $refusal);
    }

    /**
     * The period as typed, read where the organization is.
     *
     * @param  ClosureDraft  $draft  What the pages took.
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|ShownRefusal From and Until, in UTC; a
     *                                                                          refusal on each field that is
     *                                                                          empty or not a date and time.
     */
    public function moments(ClosureDraft $draft): array|ShownRefusal
    {
        $faults = [];
        $moments = [];
        foreach (['startsAt' => $draft->startsAt, 'endsAt' => $draft->endsAt] as $field => $typed) {
            $moment = $this->time->fromField($typed, $field);
            if ($moment instanceof ShownRefusal && $moment->knownCode() === RefusalCode::Unavailable) {
                return $moment;
            }
            if ($moment instanceof \DateTimeImmutable) {
                $moments[] = $moment;
            } else {
                $faults[$field] = 'Give a date and a time.';
            }
        }
        if ($faults !== [] || count($moments) !== 2) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, 'Give when the closure starts and when it ends.', $faults);
        }

        return [$moments[0], $moments[1]];
    }

    /**
     * The published sessions of the period.
     *
     * @param  ClosureDraft  $draft  What the pages took.
     * @return list<PeriodSession>|ShownRefusal The sessions; the refusal of the period or of the list.
     */
    private function eventsOf(ClosureDraft $draft): array|ShownRefusal
    {
        $period = $this->moments($draft);
        if ($period instanceof ShownRefusal) {
            return $period;
        }
        $unlisted = $this->responses->unlessRoleRefusal('readSessionNeighbors');
        if ($unlisted !== null) {
            return $unlisted;
        }
        $sessions = $this->periodEvents->between($period[0], $period[1], [SessionState::Published]);

        return $sessions instanceof Refusal ? $this->refusals->forPerson($sessions, 'listSessions') : $sessions;
    }

    /**
     * A session's title, read by its id, for a refusal that names a session the period may no longer list.
     *
     * @param  string  $sessionId  The session's id.
     */
    private function titleOf(string $sessionId): string
    {
        $session = $this->pool->readSession($sessionId)->answer();

        return $session instanceof Session ? $session->title : 'A session';
    }

    /**
     * One of the pages, with a refusal of its form or none.
     *
     * @param  view-string  $view  The page's view.
     * @param  array<string, mixed>  $data  What it draws.
     * @param  ?ShownRefusal  $refusal  The refusal it shows, or none.
     */
    private function draw(string $view, array $data, ?ShownRefusal $refusal): Response
    {
        return new Response(
            $this->views->make($view, [...$data, 'faults' => new FormFaults(self::FORM, $refusal)])->render(),
            $refusal === null ? 200 : AdminResponses::statusOf($refusal),
        );
    }
}
