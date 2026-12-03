<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Enums\WorkingTable;
use App\Jobs\People\SendProofNotice;
use App\Models\People\Person;
use App\Models\People\ProofType;
use App\Services\Audit\WorkingStore;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\People\ExpiringProofReason;
use App\Support\People\PeopleSettings;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The notice before a proof for a lower price runs out (docs/design.md MEM-23, NTF-3, NTF-4): the setting
 * `proofExpiringNoticeDays` before the day, the person who showed it is told the type and the day, so they
 * show it again in time to keep their lower price. A person may switch it off.
 *
 * Each proof is claimed once in the working table `proof_expiry_announcements`, in the transaction that
 * pushes the notice's job, so a run made twice tells nobody twice. The job checks when it sends that the
 * proof still holds ({@see ExpiringProofReason}): one ended meanwhile tells nothing.
 */
final readonly class ProofNotices
{
    /** A proof that runs out soon. */
    public const string EXPIRING = 'proof.expiring';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'j F Y';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'proofType' => 'Student ID', 'runsOutOn' => 'the day it runs out'];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  Proofs  $proofs  The proofs that run out soon, and whether one holds.
     * @param  WorkingStore  $store  The claims.
     * @param  ConnectionResolverInterface  $connections  The transaction a claim and its job are written in. Its default connection is asked at each call.
     * @param  Dispatcher  $jobs  Pushes each notice's job.
     * @param  ClockInterface  $clock  The moment a claim is made.
     * @param  SettingsReader  $settings  How many days ahead, and the organization's name.
     */
    public function __construct(
        private Notifier $notifier,
        private Proofs $proofs,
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
        $subject = 'Your {proofType} runs out on {runsOutOn}';
        $body = 'Hello {name}. The {proofType} you showed {organization} runs out on {runsOutOn}. Show it again before then to keep your lower price.';

        return [new NotificationEntry(
            key: self::EXPIRING,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: true,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: self::SAMPLES,
            reason: ExpiringProofReason::class,
            typedParameters: ['name' => 'there'],
        )];
    }

    /**
     * Claim and push the notice of every proof that holds today and runs out within the setting's days, each once.
     *
     * @return int How many were claimed now.
     */
    public function announce(): int
    {
        $today = $this->proofs->today();
        $through = CarbonImmutable::createFromFormat('!Y-m-d', $today)?->addDays($this->settings->integer(PeopleSettings::PROOF_EXPIRING_NOTICE_DAYS))->format('Y-m-d') ?? $today;
        $claimed = 0;
        foreach ($this->proofs->runningOutBy($today, $through) as $proof) {
            $claimed += $this->once($proof->public_id);
        }

        return $claimed;
    }

    /**
     * Send the notice of a proof running out to the person who showed it.
     *
     * @param  string  $proofId  The proof's public id.
     * @return bool Whether it was handed to the notifier: false for a proof gone, ended or run out
     *              meanwhile, or its person merged away.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function send(string $proofId): bool
    {
        $proof = $this->proofs->find($proofId);
        $person = $proof === null ? null : Person::query()->whereKey($proof->person_id)->first();
        $type = $proof === null ? null : ProofType::query()->whereKey($proof->proof_type_id)->first();
        if ($proof === null || $person === null || $person->isMerged() || $type === null || ! Proofs::holds($proof, $this->proofs->today())) {
            return false;
        }
        $runsOutOn = CarbonImmutable::createFromFormat('!Y-m-d', substr($proof->runs_out_on, 0, 10));
        $this->notifier->send(self::EXPIRING, new NotificationTarget(Recipient::person($person), [
            'name' => $person->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'proofType' => $type->name,
            'runsOutOn' => $runsOutOn === null ? $proof->runs_out_on : $runsOutOn->format(self::DAY_WORDS),
            'subjectId' => $proof->public_id,
        ]), self::EXPIRING.'.'.$proof->public_id);

        return true;
    }

    /**
     * Claim the notice of one proof and, where it is new, push its job, in one transaction.
     *
     * @param  string  $proofId  The proof's public id.
     * @return int 1 where it was claimed now, 0 where it was before.
     */
    private function once(string $proofId): int
    {
        return $this->connections->connection()->transaction(function () use ($proofId): int {
            $claimed = $this->store->statement(
                WorkingTable::ProofExpiryAnnouncements,
                'INSERT INTO proof_expiry_announcements (proof_id, announced_at) VALUES (?, ?::timestamptz) ON CONFLICT (proof_id) DO NOTHING',
                [$proofId, CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return 0;
            }
            $this->jobs->dispatch(new SendProofNotice($proofId));

            return 1;
        });
    }
}
