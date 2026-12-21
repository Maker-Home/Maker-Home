<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\WorkingTable;
use App\Jobs\People\SendAffiliationNotice;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\People\ExpiringAffiliationReason;
use App\Support\People\PeopleSettings;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The notice before an affiliation for a lower price expires (docs/design.md MEM-23, NTF-3, NTF-4): the setting
 * `affiliationExpiringNoticeDays` before the day, the person who holds it is told the type and the day, so they
 * show it again in time to keep their lower price. A person may switch it off.
 *
 * Each affiliation is claimed once in the working table `affiliation_expiry_announcements`, in the transaction that
 * pushes the notice's job, so a run made twice tells nobody twice. The job checks when it sends that the
 * affiliation still holds ({@see ExpiringAffiliationReason}): one ended meanwhile tells nothing.
 */
final readonly class AffiliationNotices
{
    /** An affiliation that expires soon. */
    public const string EXPIRING = 'affiliation.expiring';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'j F Y';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'affiliationType' => 'Student', 'expiresOn' => 'the day it expires'];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  Affiliations  $affiliations  The affiliations that expire soon, and whether one holds.
     * @param  WorkingStore  $store  The claims.
     * @param  ConnectionResolverInterface  $connections  The transaction a claim and its job are written in. Its default connection is asked at each call.
     * @param  Dispatcher  $jobs  Pushes each notice's job.
     * @param  ClockInterface  $clock  The moment a claim is made.
     * @param  SettingsReader  $settings  How many days ahead, and the organization's name.
     */
    public function __construct(
        private Notifier $notifier,
        private Affiliations $affiliations,
        private WorkingStore $store,
        private ConnectionResolverInterface $connections,
        private Dispatcher $jobs,
        private ClockInterface $clock,
        private SettingsReader $settings,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Your {affiliationType} affiliation expires on {expiresOn}';
        $body = 'Hello {name}. Your {affiliationType} affiliation at {organization} expires on {expiresOn}. Show that it still holds before then to keep your lower price.';

        return [new NotificationEntry(
            key: self::EXPIRING,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::MembershipAndAccount,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: true,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: self::SAMPLES,
            reason: ExpiringAffiliationReason::class,
        )];
    }

    /**
     * Claim and push the notice of every affiliation that holds today and expires within the setting's days, each once.
     *
     * @return int How many were claimed now.
     */
    public function announce(): int
    {
        $today = $this->affiliations->today();
        $through = CarbonImmutable::createFromFormat('!Y-m-d', $today)?->addDays($this->settings->integer(PeopleSettings::AFFILIATION_EXPIRING_NOTICE_DAYS))->format('Y-m-d') ?? $today;
        $claimed = 0;
        foreach ($this->affiliations->runningOutBy($today, $through) as $affiliation) {
            $claimed += $this->once($affiliation->public_id);
        }

        return $claimed;
    }

    /**
     * Send the notice of an affiliation expiring to the person who holds it.
     *
     * @param  string  $affiliationId  The affiliation's public id.
     * @return bool Whether it was handed to the notifier: false for an affiliation gone, ended or expired
     *              meanwhile, or its person merged away.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function send(string $affiliationId): bool
    {
        $affiliation = $this->affiliations->find($affiliationId);
        $person = $affiliation === null ? null : Person::query()->whereKey($affiliation->person_id)->first();
        $type = $affiliation === null ? null : AffiliationType::query()->whereKey($affiliation->affiliation_type_id)->first();
        if ($affiliation === null || $person === null || $person->isMerged() || $type === null || ! Affiliations::holds($affiliation, $this->affiliations->today())) {
            return false;
        }
        $expiresOn = CarbonImmutable::createFromFormat('!Y-m-d', substr($affiliation->expires_on, 0, 10));
        $this->notifier->send(self::EXPIRING, new NotificationTarget(Recipient::person($person), [
            'name' => $person->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'affiliationType' => $type->name,
            'expiresOn' => $expiresOn === null ? $affiliation->expires_on : $expiresOn->format(self::DAY_WORDS),
            'subjectId' => $affiliation->public_id,
        ]), self::EXPIRING.'.'.$affiliation->public_id);

        return true;
    }

    /**
     * Claim the notice of one affiliation and, where it is new, push its job, in one transaction.
     *
     * @param  string  $affiliationId  The affiliation's public id.
     * @return int 1 where it was claimed now, 0 where it was before.
     */
    private function once(string $affiliationId): int
    {
        return $this->connections->connection()->transaction(function () use ($affiliationId): int {
            $claimed = $this->store->statement(
                WorkingTable::AffiliationExpiryAnnouncements,
                'INSERT INTO affiliation_expiry_announcements (affiliation_id, announced_at) VALUES (?, ?::timestamptz) ON CONFLICT (affiliation_id) DO NOTHING',
                [$affiliationId, CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return 0;
            }
            $this->jobs->dispatch(new SendAffiliationNotice($affiliationId));

            return 1;
        });
    }
}
