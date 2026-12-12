<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\NoShows\NoShowAppealStatus;
use App\Jobs\NoShows\SendNoShowAppealNotice;
use App\Models\NoShows\NoShowAppeal;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\People\StandingPeople;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\NoShows\NoShow;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Appeals of no-shows (docs/design.md EVT-22): a person, their guardian, or the link the no-show's notice
 * carries, appeals one no-show that counts, once, while appeals of it are open; and an admin declines one
 * that waits, with a reason. Each is one transaction that takes its locks in the order every write of a
 * registration takes them: the registration's row for update first, then its person held, and for a decline
 * the appeal's row last ({@see lock()}), so two appeals of one no-show, an appeal and an excuse, and a
 * decline and an excuse are made one after the other, and the second meets what the first wrote. An
 * appeal that waits lifts nothing: a block that holds keeps holding, and one that waits is still approved
 * or declined. Declining one touches no block, and no money moves. An appeal is announced as
 * `noShow.appealed`, with its ids and never the person's words, and tells nobody; a decline tells the
 * person and each guardian under 18 ({@see NoShowAppealNotices}). Nothing is appealed or declined while the
 * migration of the appeals is pending.
 */
final readonly class NoShowAppeals
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each. Its default connection is asked at each call.
     * @param  StandingPeople  $people  Holds the registration's person.
     * @param  NoShowLadder  $ladder  Whether the no-show counts.
     * @param  NoShowAppealStatusService  $standings  When appeals of it close, and an appeal's status.
     * @param  RegistrationBlockTerms  $terms  The moment now.
     * @param  HookAnnouncer  $hooks  Announces an appeal.
     * @param  Dispatcher  $jobs  Pushes the notice of a decline.
     * @param  NoShowAppealsTable  $table  Whether the appeals' records are there yet.
     * @param  KeyColumns  $keyColumns  Writes who declined it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private StandingPeople $people,
        private NoShowLadder $ladder,
        private NoShowAppealStatusService $standings,
        private RegistrationBlockTerms $terms,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private NoShowAppealsTable $table,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Appeal a no-show, with the person's words.
     *
     * @param  Registration  $registration  The registration, a no-show.
     * @param  string  $reason  Why, in the person's words.
     * @return NoShowAppeal|Refusal The appeal made; a refusal with code `notANoShow` for a registration that
     *                              is not a no-show, `appealClosed` for one appealed already, one that no
     *                              longer counts and one whose appeals closed, and `unavailable` while
     *                              the migration of the appeals is pending.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function appeal(Registration $registration, string $reason): NoShowAppeal|Refusal
    {
        if (! $this->table->isThere()) {
            return new Refusal(RefusalCode::Unavailable, 'You can\'t appeal a missed class yet. Please try again later.', 'The migration of the appeals of no-shows is pending.');
        }

        return $this->connections->connection()->transaction(function () use ($registration, $reason): NoShowAppeal|Refusal {
            [$person, $locked] = $this->hold($registration);
            $noShow = $this->noShowOf($person, $locked);
            if ($noShow === null) {
                return new Refusal(RefusalCode::NotANoShow, 'You can\'t appeal this class, because you weren\'t marked as missing it.', 'The registration is not a no-show.');
            }
            $standing = $this->standings->of([$locked->id => $locked], [$locked->id => $noShow->counts])[$locked->id];
            if ($standing->appeal !== null) {
                return new Refusal(RefusalCode::AppealClosed, 'You can\'t appeal this class again.', 'The no-show is appealed already.');
            }
            if (! $noShow->counts) {
                return new Refusal(RefusalCode::AppealClosed, 'You can\'t appeal this class, because it no longer counts against you.', 'The no-show does not count.');
            }
            if ($standing->closesAt === null || $standing->closesAt <= $this->terms->now()) {
                return new Refusal(RefusalCode::AppealClosed, "You can't appeal after {$standing->lastDay}.", 'Appeals of the no-show closed.');
            }
            $appeal = new NoShowAppeal(['event_registration_id' => $locked->id, 'reason' => $reason]);
            $appeal->save();
            $this->hooks->announce(HookName::NoShowAppealed, [
                'noShowAppealId' => $appeal->public_id,
                'eventRegistrationId' => $locked->public_id,
                'personId' => $person->public_id,
            ]);

            return $appeal;
        });
    }

    /**
     * Decline an appeal that waits, with the admin's words. The person and each guardian under 18 are told,
     * and not why.
     *
     * @param  NoShowAppeal  $appeal  The appeal.
     * @param  ActedBy  $by  The admin who declines it, or the integration key.
     * @param  string  $reason  Why.
     * @return NoShowAppeal|Refusal The appeal as stored now; a refusal with code `appealClosed` for one that no
     *                              longer waits.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function decline(NoShowAppeal $appeal, ActedBy $by, string $reason): NoShowAppeal|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($appeal, $by, $reason): NoShowAppeal|Refusal {
            [$person, $registration, $locked] = $this->lock($appeal);
            if ($this->statusOf($locked, $person, $registration) !== NoShowAppealStatus::Pending) {
                return new Refusal(RefusalCode::AppealClosed, 'You can\'t decline this appeal, because it was already decided or withdrawn.', 'The appeal is not pending.');
            }
            $locked->fill(['declined_at' => CarbonImmutable::instance($this->terms->now()), ...$this->keyColumns->columns($by, 'no_show_appeals', 'declined'), 'decline_reason' => $reason]);
            $locked->save();
            $this->jobs->dispatch(new SendNoShowAppealNotice(NoShowAppealNotices::DECLINED, $locked->public_id));

            return $locked;
        });
    }

    /**
     * Lock an appeal for a decision, inside the transaction: its registration's row first, then its person
     * held, then the appeal's row, the order an excuse of its no-show takes the same rows in. The check of a
     * decline's `If-Match` takes them through here ({@see NoShowAppealRecordResource}).
     *
     * @param  NoShowAppeal  $appeal  The appeal.
     * @return array{0: Person, 1: Registration, 2: NoShowAppeal} Its person, its registration and the appeal, as stored now.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function lock(NoShowAppeal $appeal): array
    {
        [$person, $registration] = $this->hold(Registration::query()->whereKey($appeal->event_registration_id)->firstOrFail());

        return [$person, $registration, NoShowAppeal::query()->whereKey($appeal->id)->lockForUpdate()->firstOrFail()];
    }

    /**
     * Where an appeal stands now.
     *
     * @param  NoShowAppeal  $appeal  The appeal.
     * @param  Person  $person  Its registration's person.
     * @param  Registration  $registration  Its registration, as stored now.
     */
    public function statusOf(NoShowAppeal $appeal, Person $person, Registration $registration): NoShowAppealStatus
    {
        $noShow = $this->noShowOf($person, $registration);

        return NoShowAppealStatusService::statusOf($appeal, $registration, $noShow !== null && $noShow->counts, NoShowAppealStatusService::endedEarly([$registration->id])[$registration->id] ?? null);
    }

    /**
     * The appeal of a registration while it waits; null for none, and while the migration of the appeals
     * is pending. Asked under the registration's lock, before an excuse is written.
     *
     * @param  Person  $person  The registration's person.
     * @param  Registration  $registration  The registration, as stored now.
     */
    public function waitingOf(Person $person, Registration $registration): ?NoShowAppeal
    {
        if (! $this->table->isThere()) {
            return null;
        }
        $appeal = NoShowAppeal::query()->where('event_registration_id', $registration->id)->lockForUpdate()->first();

        return $appeal !== null && $this->statusOf($appeal, $person, $registration) === NoShowAppealStatus::Pending ? $appeal : null;
    }

    /**
     * Lock the registration's row, then hold its person, inside the transaction.
     *
     * @param  Registration  $registration  The registration.
     * @return array{0: Person, 1: Registration}
     *
     * @throws RecordGone When the person was merged into another.
     */
    private function hold(Registration $registration): array
    {
        $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
        $person = Person::query()->whereKey($locked->person_id)->firstOrFail();
        $this->people->hold($person);

        return [$person, $locked];
    }

    /**
     * The registration's place on its person's ladder; null where it is not a no-show.
     *
     * @param  Person  $person  Its person.
     * @param  Registration  $registration  The registration.
     */
    private function noShowOf(Person $person, Registration $registration): ?NoShow
    {
        foreach ($this->ladder->getByPerson([$person])[$person->id] as $noShow) {
            if ($noShow->registration->id === $registration->id) {
                return $noShow;
            }
        }

        return null;
    }
}
