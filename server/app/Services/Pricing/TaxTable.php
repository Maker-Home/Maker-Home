<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineKind;
use App\Models\Pricing\LineKindTaxClass;
use App\Models\Pricing\Tax;
use App\Models\Pricing\TaxClass;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\DueItem;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * The tax table (docs/design.md PAY-65 to PAY-67, PAY-72, D95): the one place a tax class is set, a kind
 * of line put in one, a rate added, and the taxes on a line found for a day. Who may change it is the
 * permission function's; each change is audited, with the person who made it.
 *
 * Nothing is taxed until the treasurer says so: a kind of line is in no class until it is put in one, and
 * a class is untaxed until it is switched to taxed, which takes the advice it was switched on and a rate
 * to charge. A kind is put in a taxed class on somebody's advice too, so no charge becomes taxed with no
 * advice on record (PAY-72). A thing can set its own line apart in another class (PAY-67), by the key its
 * {@see DueItem} carries; it is set apart only through {@see self::setApart()}, under the same permission
 * and on advice where the class is taxed, as a kind is. A rate is never edited and never starts before the day it is added, so no price
 * already worked out for a day changes after it (P7); a rate of nothing ends a tax from its day. A rate
 * entered wrongly is corrected by adding another of the same tax for the same day, which is today or later:
 * the newest rate of a tax for a day is the one in force, and the one it replaced stays on the record. A
 * tax is named once in a class: a name that differs from one the class has only by case is refused.
 *
 * A class is set under a named lock on its key, and a kind put in a class under one on the kind, each
 * taken for the transaction before the read, so two requests that first make one class, or first place
 * one kind, take turns, and the second is answered as the first left it, never an error.
 */
final readonly class TaxTable
{
    /** The name of the lock a class is set under, before its key. */
    private const string CLASS_LOCK_PREFIX = 'pricing.taxClass:';

    /** The name of the lock a kind of line is put in a class under, before the kind. */
    private const string KIND_LOCK_PREFIX = 'pricing.lineKindTaxClass:';

    /** How long a change waits for another request changing the same class or kind, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  NamedLock  $locks  The locks a class is made and a kind first placed under.
     */
    public function __construct(
        private ConnectionInterface $database,
        private MembershipDays $days,
        private NamedLock $locks,
    ) {}

    /**
     * Every tax class, by its key.
     *
     * @return list<TaxClass>
     */
    public function classes(): array
    {
        return array_values(TaxClass::query()->orderBy('key')->get()->all());
    }

    /**
     * Every rate of a class that stands, by the tax's name and then its first day: for each tax and day the
     * newest rate, a rate a newer one corrected being left out.
     *
     * @param  TaxClass  $class  The class.
     * @return list<Tax>
     */
    public function ratesOf(TaxClass $class): array
    {
        $standing = [];
        foreach (Tax::query()->where('tax_class_id', $class->id)->orderBy('name')->orderBy('starts_on')->orderBy('id')->get() as $rate) {
            $standing[$rate->name."\n".$rate->starts_on] = $rate;
        }

        return array_values($standing);
    }

    /**
     * The class each kind of line is in, every kind of the catalogue, in its order.
     *
     * @return array<string, ?TaxClass> By the kind's value; null for a kind in no class.
     */
    public function kindClasses(): array
    {
        $classes = [];
        foreach (TaxClass::query()->get() as $class) {
            $classes[$class->id] = $class;
        }
        $rows = [];
        foreach (LineKindTaxClass::query()->get() as $row) {
            $rows[$row->line_kind->value] = $row->tax_class_id === null ? null : ($classes[$row->tax_class_id] ?? null);
        }
        $answer = [];
        foreach (InvoiceLineKind::cases() as $kind) {
            $answer[$kind->value] = $rows[$kind->value] ?? null;
        }

        return $answer;
    }

    /**
     * A class by its key, or null.
     *
     * @param  string  $key  The key as it arrived.
     */
    public function findClass(string $key): ?TaxClass
    {
        return TaxClass::query()->where('key', $key)->first();
    }

    /**
     * Set a class by its key, making it where there is none: its name, whether it is taxed, and on whose
     * advice. A setting that changes nothing writes nothing.
     *
     * @param  string  $key  The class's key.
     * @param  string  $name  Its name.
     * @param  bool  $taxed  Whether its lines are taxed.
     * @param  ?string  $advisedBy  On whose advice it is set (PAY-72); required where it is taxed.
     * @return TaxClass|Refusal A refusal with code `malformed` naming `advisedBy` for a taxed class with
     *                          nobody's advice, or `taxRateNeeded` for a class switched to taxed that holds
     *                          no rate above nothing in force or dated ahead: a rate is added to it first,
     *                          and may start on a later day.
     *
     * @throws \RuntimeException When another request setting the same class holds it past the wait.
     */
    public function setClass(string $key, string $name, bool $taxed, ?string $advisedBy): TaxClass|Refusal
    {
        if ($taxed && $advisedBy === null) {
            return StandardRefusals::malformed(['advisedBy' => 'A class is taxed on somebody\'s advice: say whose.']);
        }

        return $this->database->transaction(function () use ($key, $name, $taxed, $advisedBy): TaxClass|Refusal {
            $this->lock(self::CLASS_LOCK_PREFIX.$key);
            $class = TaxClass::query()->where('key', $key)->lockForUpdate()->first() ?? new TaxClass(['key' => $key]);
            if ($taxed && (! $class->exists || ! $this->chargesSomething($class))) {
                return new Refusal(RefusalCode::TaxRateNeeded, 'A class is taxed once it has a rate above nothing: add the rate first. It may start on a later day.', 'The class holds no rate above nothing in force or dated ahead, so taxed would charge nothing; add a rate with addTaxRate first.', ['taxed' => 'The class holds no rate above nothing.']);
            }
            $class->fill(['name' => $name, 'taxed' => $taxed, 'advised_by' => $advisedBy]);
            if (! $class->exists || $class->isDirty()) {
                $class->save();
            }

            return $class;
        });
    }

    /**
     * Put a kind of line in a class, or in none, on whose advice. A change that changes nothing writes
     * nothing.
     *
     * @param  InvoiceLineKind  $kind  The kind.
     * @param  ?TaxClass  $class  The class; null for none, so it is not taxed.
     * @param  ?string  $advisedBy  On whose advice (PAY-72): required where the class is taxed, as it is read
     *                              under its lock, and kept on the kind's row; null where nobody's was given.
     * @return LineKindTaxClass|Refusal A refusal with code `malformed` naming `advisedBy` for a taxed class
     *                                  with nobody's advice.
     *
     * @throws \RuntimeException When another request placing the same kind holds it past the wait.
     */
    public function putKindInClass(InvoiceLineKind $kind, ?TaxClass $class, ?string $advisedBy): LineKindTaxClass|Refusal
    {
        return $this->database->transaction(function () use ($kind, $class, $advisedBy): LineKindTaxClass|Refusal {
            $this->lock(self::KIND_LOCK_PREFIX.$kind->value);
            $locked = $class === null ? null : TaxClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();
            if ($locked !== null && $locked->taxed && $advisedBy === null) {
                return StandardRefusals::malformed(['advisedBy' => 'A kind is put in a taxed class on somebody\'s advice: say whose.']);
            }
            $row = LineKindTaxClass::query()->where('line_kind', $kind->value)->lockForUpdate()->first() ?? new LineKindTaxClass(['line_kind' => $kind]);
            $row->tax_class_id = $locked?->id;
            $row->advised_by = $advisedBy;
            if (! $row->exists || $row->isDirty()) {
                $row->save();
            }

            return $row;
        });
    }

    /**
     * Set a thing's own lines apart in a class, or put them back in their kind's (PAY-67), on whose advice:
     * the one place a thing is set apart, so it is held to what putting a kind in a class is held to. The
     * class is read under its lock, so it cannot be switched to taxed between the check and the write, and
     * the thing's own part writes the key and the advice on its row in the same transaction.
     *
     * @template TThing of object
     *
     * @param  ?string  $classKey  The key of the class; null for none, so the thing's lines are in their
     *                             kind's class.
     * @param  ?string  $advisedBy  On whose advice: required where the class is taxed, and kept on the
     *                              thing's row; null where nobody's was given.
     * @param  \Closure(?TaxClass, ?string): TThing  $write  Writes the class's key, null for none, and the
     *                                                       advice on the thing's own row, and answers the
     *                                                       thing.
     * @return TThing|Refusal A refusal: `unknownReference` naming `taxClassKey` for a key no class has;
     *                        `malformed` naming `advisedBy` for a taxed class with nobody's advice.
     */
    public function setApart(?string $classKey, ?string $advisedBy, \Closure $write): object
    {
        return $this->database->transaction(static function () use ($classKey, $advisedBy, $write): object {
            $class = $classKey === null ? null : TaxClass::query()->where('key', $classKey)->lockForUpdate()->first();
            if ($classKey !== null && $class === null) {
                return new Refusal(RefusalCode::UnknownReference, 'There is no tax class with that key.', 'taxClassKey names no tax class; set the class first.', ['taxClassKey' => 'No class has this key.']);
            }
            if ($class !== null && $class->taxed && $advisedBy === null) {
                return StandardRefusals::malformed(['advisedBy' => 'A thing is set apart in a taxed class on somebody\'s advice: say whose.']);
            }

            return $write($class, $advisedBy);
        });
    }

    /**
     * Add a rate of a tax to a class.
     *
     * @param  TaxClass  $class  The class.
     * @param  string  $name  The tax's name: a rate of a name the class has takes over from its day, and one
     *                        for a day a rate of it already starts on corrects that rate.
     * @param  int  $rateMillionths  The rate, in millionths: 7.5% is 75000.
     * @param  string  $startsOn  The first day it is in force, `Y-m-d`: today or later.
     * @return Tax|Refusal A refusal with code `malformed` naming `startsOn` for a day before today, read once
     *                     the class is locked, so a rate that waited on the lock past midnight is refused; or
     *                     naming `name` for a name that differs from a tax the class has only by case,
     *                     which the refusal names.
     */
    public function addRate(TaxClass $class, string $name, int $rateMillionths, string $startsOn): Tax|Refusal
    {
        return $this->database->transaction(function () use ($class, $name, $rateMillionths, $startsOn): Tax|Refusal {
            TaxClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();
            if ($startsOn < $this->days->today()) {
                return StandardRefusals::malformed(['startsOn' => 'A rate starts today or later: a price already worked out never changes.']);
            }
            foreach (Tax::query()->where('tax_class_id', $class->id)->distinct()->pluck('name') as $held) {
                $held = (string) $held;
                if ($held !== $name && mb_strtolower($held) === mb_strtolower($name)) {
                    return StandardRefusals::malformed(['name' => "The class has the tax '{$held}': name it exactly so, or a second tax is charged beside it."]);
                }
            }
            $tax = new Tax(['tax_class_id' => $class->id, 'name' => $name, 'rate_millionths' => $rateMillionths, 'starts_on' => $startsOn]);
            $tax->save();

            return $tax;
        });
    }

    /**
     * The class a thing's line is priced in and the taxes in force on it on a day: for each tax of its
     * class, the newest of the rates that started latest on or before the day, leaving out a tax whose rate
     * then is nothing. A taxed class charges nothing before its first rate's day. The answer is the class's
     * key, null for none, with its taxes by name, none for no class or an untaxed one; or null where the
     * thing names a class there is none of.
     *
     * @param  DueItem  $item  The thing; the key it carries, if any, names its class, and otherwise its
     *                         kind's class does.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array{classKey: ?string, taxes: list<array{name: string, rateMillionths: int}>}|null
     */
    public function taxesOn(DueItem $item, string $day): ?array
    {
        if ($item->taxClassKey !== null) {
            $class = $this->findClass($item->taxClassKey);
            if ($class === null) {
                return null;
            }
        } else {
            $row = LineKindTaxClass::query()->where('line_kind', $item->kind->value)->first();
            $class = $row?->tax_class_id === null ? null : TaxClass::query()->whereKey($row->tax_class_id)->first();
        }
        if ($class === null || ! $class->taxed) {
            return ['classKey' => $class?->key, 'taxes' => []];
        }
        $inForce = [];
        foreach (Tax::query()->where('tax_class_id', $class->id)->where('starts_on', '<=', $day)->orderBy('name')->orderBy('starts_on')->orderBy('id')->get() as $rate) {
            $inForce[$rate->name] = $rate->rate_millionths;
        }
        $taxes = [];
        foreach ($inForce as $name => $rate) {
            if ($rate > 0) {
                $taxes[] = ['name' => (string) $name, 'rateMillionths' => $rate];
            }
        }

        return ['classKey' => $class->key, 'taxes' => $taxes];
    }

    /**
     * Whether a class charges something now or later: some tax of it has a standing rate above nothing in
     * force today, or one dated ahead. A class whose only rates are of nothing is not.
     *
     * @param  TaxClass  $class  The class, saved.
     */
    private function chargesSomething(TaxClass $class): bool
    {
        $today = $this->days->today();
        $inForce = [];
        foreach ($this->ratesOf($class) as $rate) {
            if ($rate->starts_on > $today) {
                if ($rate->rate_millionths > 0) {
                    return true;
                }
            } else {
                $inForce[$rate->name] = $rate->rate_millionths;
            }
        }

        return array_filter($inForce, static fn (int $rate): bool => $rate > 0) !== [];
    }

    /**
     * Take a named lock for the open transaction.
     *
     * @param  string  $name  The lock's name.
     *
     * @throws \RuntimeException When another request holds it past the wait.
     */
    private function lock(string $name): void
    {
        if (! $this->locks->takeForTransaction($name, self::LOCK_WAIT_SECONDS, $this->database)) {
            throw new \RuntimeException('Another request changing the same part of the tax table did not finish in time.');
        }
    }
}
