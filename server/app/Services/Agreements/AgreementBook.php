<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementVersion;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\AgreementChange;
use App\Support\Agreements\NewAgreement;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The agreements and their versions (docs/design.md AGR-1, AGR-3, MEM-6): the one place an agreement is
 * made, changed, given a new version, found and listed. Who may do so is the permission function's; each
 * change is audited.
 *
 * An agreement is made with the text of its first version, so every agreement has a current version: the
 * newest. A version is published under a lock on its agreement, the one a signature takes too, so a
 * signature of the version that was current is never recorded after a newer one took effect. A version
 * takes effect when it is published and is never changed; its number is one more than the last.
 *
 * Whether an agreement holds memberships is kept as the first day it does: turned on, it is today, so a
 * membership whose cover began earlier is never held for it; turned off, it is cleared.
 */
final readonly class AgreementBook
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  The time now and today, in the organization's days.
     * @param  HookAnnouncer  $hooks  Announces a version published.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private MembershipDays $days,
        private HookAnnouncer $hooks,
    ) {}

    /**
     * Make an agreement with its first version.
     *
     * @param  NewAgreement  $agreement  Its facts and its first text.
     * @return Agreement|Refusal A refusal with code `malformed` naming `key` for a key in use already.
     */
    public function create(NewAgreement $agreement): Agreement|Refusal
    {
        return $this->database->transaction(function () use ($agreement): Agreement|Refusal {
            if (Agreement::query()->where('key', $agreement->key)->exists()) {
                return StandardRefusals::malformed(['key' => 'An agreement has this key already.']);
            }
            $record = new Agreement([
                'key' => $agreement->key,
                'name' => $agreement->name,
                'holds_memberships_from' => $agreement->holdsMemberships ? $this->days->today() : null,
                'signature_lifetime_days' => $agreement->signatureLifetimeDays,
            ]);
            $record->save();
            $this->publishLocked($record, $agreement->text, 1);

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
                $stored->holds_memberships_from = $this->days->today();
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
     * announce it once it commits. Those who signed an earlier version stay current (AGR-3).
     *
     * @param  Agreement  $agreement  The agreement.
     * @param  string  $text  The exact text.
     */
    public function publish(Agreement $agreement, string $text): AgreementVersion
    {
        return $this->database->transaction(function () use ($agreement, $text): AgreementVersion {
            $this->lock($agreement);
            $last = (int) AgreementVersion::query()->where('agreement_id', $agreement->id)->max('number');

            return $this->publishLocked($agreement, $text, $last + 1);
        });
    }

    /**
     * Take the lock on an agreement that publishing and signing take, until the transaction ends.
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
     * The current version of each of some agreements, the one with the highest number.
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
        foreach (AgreementVersion::query()->whereIn('agreement_id', $ids)->orderBy('number')->get() as $version) {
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
     * Save a version under the agreement's lock and announce it.
     *
     * @param  Agreement  $agreement  The agreement, locked or new in this transaction.
     * @param  string  $text  The exact text.
     * @param  int  $number  Its number.
     */
    private function publishLocked(Agreement $agreement, string $text, int $number): AgreementVersion
    {
        $version = new AgreementVersion([
            'agreement_id' => $agreement->id,
            'number' => $number,
            'text' => $text,
            'takes_effect_at' => $this->days->now(),
        ]);
        $version->save();
        $this->hooks->announce(HookName::AgreementVersionPublished, ['agreementKey' => $agreement->key, 'versionNumber' => $number]);

        return $version;
    }
}
