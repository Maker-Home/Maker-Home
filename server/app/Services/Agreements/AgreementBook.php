<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementVersion;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\AgreementChange;
use App\Support\Agreements\NewAgreement;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Memberships\MembershipFacts;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The agreements and their versions (docs/design.md AGR-1, AGR-3, MEM-6): the one place an agreement is
 * made, changed, given a new version, found and listed. Who may do so is the permission function's; each
 * change is audited.
 *
 * An agreement is made with the text of its first version, so every agreement has a current version: the
 * newest. A version is published under a lock on its agreement that shuts out every signer, and a
 * signature takes a shared lock on it, so a signature of the version that was current is never recorded
 * after a newer one took effect, while signers of one agreement pass each other and never wait on one
 * another. A version takes effect when it is published and is never changed; its number is one more than
 * the last.
 *
 * Whether an agreement holds memberships is kept as the first day it does: turned on, it is tomorrow, so
 * a membership whose cover began earlier, today included, is never held for it, and nobody already in
 * good standing turns pending (the plan's decision 44); turned off, it is cleared. Turned on while on, it
 * keeps its day. The day is kept as it is now and keeps no history, so a hold switched off and on again
 * frees for good everyone it held before, past days read again included.
 */
final readonly class AgreementBook
{
    /**
     * The columns of a version read to know which it is, when it took effect and by when everyone must sign
     * it again, its text left out.
     */
    public const array VERSION_FACTS = ['id', 'agreement_id', 'number', 'takes_effect_at', 'sign_again_by'];

    /** The named lock two makers of one key take in turn, followed by the key. */
    private const string KEY_LOCK_PREFIX = 'agreements.key:';

    /** How long a maker waits for another making the same key, in seconds. */
    private const float KEY_LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  The time now and today, in the organization's days.
     * @param  HookAnnouncer  $hooks  Announces a version published.
     * @param  NamedLock  $locks  Puts two makers of one key one after the other.
     * @param  SignAgainByColumn  $signAgainBy  Whether a version keeps its day to sign again by yet.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private MembershipDays $days,
        private HookAnnouncer $hooks,
        private NamedLock $locks,
        private SignAgainByColumn $signAgainBy,
    ) {}

    /**
     * Make an agreement with its first version.
     *
     * @param  NewAgreement  $agreement  Its facts and its first text.
     * @return Agreement|Refusal A refusal with code `agreementKeyTaken` naming `key` for a key in use
     *                           already, which two made at once with one key are told whichever goes second.
     *
     * @throws \RuntimeException When another request making the same key did not finish in time.
     */
    public function create(NewAgreement $agreement): Agreement|Refusal
    {
        return $this->database->transaction(function () use ($agreement): Agreement|Refusal {
            if (! $this->locks->takeForTransaction(self::KEY_LOCK_PREFIX.$agreement->key, self::KEY_LOCK_WAIT_SECONDS, $this->database)) {
                throw new \RuntimeException('Another request making an agreement with the same key did not finish in time.');
            }
            if (Agreement::query()->where('key', $agreement->key)->exists()) {
                return new Refusal(RefusalCode::AgreementKeyTaken, 'There is an agreement with this key already. Choose another.', 'An agreement with this key exists.', ['key' => 'An agreement has this key already.']);
            }
            $record = new Agreement([
                'key' => $agreement->key,
                'name' => $agreement->name,
                'holds_memberships_from' => $agreement->holdsMemberships ? $this->tomorrow() : null,
                'signature_lifetime_days' => $agreement->signatureLifetimeDays,
            ]);
            $record->save();
            $this->publishLocked($record, $agreement->text, 1, null);

            return $record;
        });
    }

    /**
     * Change an agreement's name, whether it holds memberships and how long a signature counts: each sent,
     * and nothing else. A change that changes nothing writes nothing.
     *
     * @param  Agreement  $agreement  The agreement; it is given the stored values after the change.
     * @param  AgreementChange  $change  What changes.
     */
    public function change(Agreement $agreement, AgreementChange $change): Agreement
    {
        return $this->database->transaction(function () use ($agreement, $change): Agreement {
            $stored = Agreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            if ($change->name !== null) {
                $stored->name = $change->name;
            }
            if ($change->holdsMemberships === true && $stored->holds_memberships_from === null) {
                $stored->holds_memberships_from = $this->tomorrow();
            }
            if ($change->holdsMemberships === false) {
                $stored->holds_memberships_from = null;
            }
            if ($change->setsLifetime) {
                $stored->signature_lifetime_days = $change->signatureLifetimeDays;
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            $agreement->setRawAttributes($stored->getAttributes(), true);

            return $agreement;
        });
    }

    /**
     * Publish a new version of an agreement, which takes effect now and becomes the current one, and
     * announce it once it commits. Where it does not require everyone to sign again, those who signed an
     * earlier version stay current; where it does, from its day a signature of an earlier version no
     * longer counts (AGR-3). The day is the caller's to have checked as after today.
     *
     * @param  Agreement  $agreement  The agreement.
     * @param  string  $text  The exact text.
     * @param  ?string  $signAgainBy  The day by which everyone must sign it again, `Y-m-d`; null for none.
     *
     * @throws \LogicException When a day is given while the migration that keeps it has not run.
     */
    public function publish(Agreement $agreement, string $text, ?string $signAgainBy = null): AgreementVersion
    {
        return $this->database->transaction(function () use ($agreement, $text, $signAgainBy): AgreementVersion {
            $this->lock($agreement);
            $last = (int) AgreementVersion::query()->where('agreement_id', $agreement->id)->max('number');

            return $this->publishLocked($agreement, $text, $last + 1, $signAgainBy);
        });
    }

    /**
     * Take the lock on an agreement that publishing takes, until the transaction ends: it waits for every
     * signer of the agreement and shuts out new ones.
     *
     * @param  Agreement  $agreement  The agreement.
     *
     * @throws \LogicException When no transaction is open, where the lock would end at once.
     */
    public function lock(Agreement $agreement): void
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('An agreement is locked inside a transaction.');
        }
        Agreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Take the lock on an agreement that a signature takes, until the transaction ends: shared with every
     * other signer, so none waits on another and two that sign two agreements in opposite orders never
     * deadlock, and shut out by a version being published.
     *
     * @param  Agreement  $agreement  The agreement.
     *
     * @throws \LogicException When no transaction is open, where the lock would end at once.
     */
    public function lockToSign(Agreement $agreement): void
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('An agreement is locked inside a transaction.');
        }
        Agreement::query()->whereKey($agreement->id)->sharedLock()->firstOrFail();
    }

    /**
     * An agreement by its key, or null.
     *
     * @param  string  $key  The key as it arrived.
     */
    public function find(string $key): ?Agreement
    {
        return Agreement::query()->where('key', $key)->first();
    }

    /**
     * One version of an agreement by its number, or null.
     *
     * @param  Agreement  $agreement  The agreement.
     * @param  int  $number  The number.
     */
    public function findVersion(Agreement $agreement, int $number): ?AgreementVersion
    {
        return AgreementVersion::query()->where('agreement_id', $agreement->id)->where('number', $number)->first();
    }

    /**
     * The agreement a version is of.
     *
     * @param  AgreementVersion  $version  The version.
     */
    public function agreementOf(AgreementVersion $version): Agreement
    {
        return Agreement::query()->whereKey($version->agreement_id)->firstOrFail();
    }

    /**
     * One page of the agreements, by their keys.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Agreement>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Agreement::query()->orderBy('key');

        /** @var Page<Agreement>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The current version of each of some agreements, the one with the highest number, without its text:
     * its row key, its agreement, its number and when it took effect. The text is read by
     * {@see findVersion()}, or with {@see withText()}.
     *
     * @param  list<Agreement>  $agreements  The agreements.
     * @return array<int, AgreementVersion> By the agreements' row keys.
     *
     * @throws \LogicException When an agreement has no version, which one made here never lacks.
     */
    public function currentVersions(array $agreements): array
    {
        if ($agreements === []) {
            return [];
        }
        $ids = array_map(static fn (Agreement $agreement): int => $agreement->id, $agreements);
        $current = [];
        $newest = AgreementVersion::query()->whereIn('agreement_id', $ids)
            ->whereNotExists(static function (QueryBuilder $newer): void {
                $newer->from('agreement_versions as newer')->whereColumn('newer.agreement_id', 'agreement_versions.agreement_id')->whereColumn('newer.number', '>', 'agreement_versions.number');
            })
            ->get($this->versionFacts());
        foreach ($newest as $version) {
            $current[$version->agreement_id] = $version;
        }
        foreach ($ids as $id) {
            if (! isset($current[$id])) {
                throw new \LogicException('An agreement is made with its first version.');
            }
        }

        return $current;
    }

    /**
     * The columns of a version read to know which it is, {@see VERSION_FACTS}, leaving out its day to sign
     * again by while the migration that adds it has not run.
     *
     * @return list<string>
     */
    public function versionFacts(): array
    {
        return $this->signAgainBy->isThere() ? self::VERSION_FACTS : array_values(array_diff(self::VERSION_FACTS, ['sign_again_by']));
    }

    /**
     * Whether a version keeps its day to sign again by yet, the migration that adds it run.
     */
    public function keepsSignAgainBy(): bool
    {
        return $this->signAgainBy->isThere();
    }

    /**
     * The day after today, in the organization's days: the first day a hold switched on now holds a
     * cover from.
     */
    private function tomorrow(): string
    {
        return MembershipFacts::addDays($this->days->today(), 1);
    }

    /**
     * Some versions read again with their text, in the order given.
     *
     * @param  list<AgreementVersion>  $versions  The versions, as {@see currentVersions()} gives them.
     * @return list<AgreementVersion>
     */
    public function withText(array $versions): array
    {
        if ($versions === []) {
            return [];
        }
        $full = AgreementVersion::query()->whereKey(array_map(static fn (AgreementVersion $version): int => $version->id, $versions))->get()->keyBy('id');

        return array_map(static fn (AgreementVersion $version): AgreementVersion => $full[$version->id] ?? throw new \LogicException('A version is never removed.'), $versions);
    }

    /**
     * Save a version under the agreement's lock and announce it. Its text is kept as it was sent, with
     * each line ending a line feed: a browser's form sends a carriage return and a line feed, and a
     * text pasted from elsewhere may end its lines with a carriage return alone.
     *
     * @param  Agreement  $agreement  The agreement, locked or new in this transaction.
     * @param  string  $text  The exact text.
     * @param  int  $number  Its number.
     * @param  ?string  $signAgainBy  The day by which everyone must sign it again; null for none. The
     *                                column is written only once it is there.
     *
     * @throws \LogicException When a day is given while the column is not there, which the request refuses.
     */
    private function publishLocked(Agreement $agreement, string $text, int $number, ?string $signAgainBy): AgreementVersion
    {
        if ($signAgainBy !== null && ! $this->signAgainBy->isThere()) {
            throw new \LogicException('A day to sign again by is kept only once the migration that adds it has run.');
        }
        $kept = $signAgainBy;
        $version = new AgreementVersion([
            'agreement_id' => $agreement->id,
            'number' => $number,
            'text' => self::withLineFeeds($text),
            'takes_effect_at' => $this->days->now(),
            ...($this->signAgainBy->isThere() ? ['sign_again_by' => $kept] : []),
        ]);
        $version->save();
        $this->hooks->announce(HookName::AgreementVersionPublished, ['agreementKey' => $agreement->key, 'versionNumber' => $number, 'signAgainBy' => $kept]);

        return $version;
    }

    /**
     * A text with each line ending, a carriage return and a line feed or a carriage return alone, made a
     * line feed. Nothing else in it changes.
     *
     * @param  string  $text  The text.
     */
    private static function withLineFeeds(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
