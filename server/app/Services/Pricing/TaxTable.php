<?php

declare(strict_types=1);

namespace App\Services\Pricing;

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
 * {@see DueItem} carries. A rate is never edited and never starts before the day it is added, so no price
 * already worked out for a day changes after it (P7); a rate of nothing ends a tax from its day. A rate
 * entered wrongly is corrected by adding another of the same tax for the same day, which is today or later:
 * the newest rate of a tax for a day is the one in force, and the one it replaced stays on the record. A
 * tax is named once in a class: a name that differs from one the class has only by case is refused.
 */
final readonly class TaxTable
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  MembershipDays  $days  Today, in the organization's days.
     */
    public function __construct(
        private ConnectionInterface $database,
        private MembershipDays $days,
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
     *                          no rate: a rate is added to it first, and may start on a later day.
     */
    public function setClass(string $key, string $name, bool $taxed, ?string $advisedBy): TaxClass|Refusal
    {
        if ($taxed && $advisedBy === null) {
            return StandardRefusals::malformed(['advisedBy' => 'A class is taxed on somebody\'s advice: say whose.']);
        }

        return $this->database->transaction(static function () use ($key, $name, $taxed, $advisedBy): TaxClass|Refusal {
            $class = TaxClass::query()->where('key', $key)->lockForUpdate()->first() ?? new TaxClass(['key' => $key]);
            if ($taxed && (! $class->exists || ! Tax::query()->where('tax_class_id', $class->id)->exists())) {
                return new Refusal(RefusalCode::TaxRateNeeded, 'A class is taxed once it has a rate: add the rate first. It may start on a later day.', 'The class holds no rate, so taxed would charge nothing; add a rate with addTaxRate first.', ['taxed' => 'The class holds no rate.']);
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
     */
    public function putKindInClass(InvoiceLineKind $kind, ?TaxClass $class, ?string $advisedBy): LineKindTaxClass|Refusal
    {
        return $this->database->transaction(static function () use ($kind, $class, $advisedBy): LineKindTaxClass|Refusal {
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
     * Add a rate of a tax to a class.
     *
     * @param  TaxClass  $class  The class.
     * @param  string  $name  The tax's name: a rate of a name the class has takes over from its day, and one
     *                        for a day a rate of it already starts on corrects that rate.
     * @param  int  $rateMillionths  The rate, in millionths: 7.5% is 75000.
     * @param  string  $startsOn  The first day it is in force, `Y-m-d`: today or later.
     * @return Tax|Refusal A refusal with code `malformed` naming `startsOn` for a day before today, or naming
     *                     `name` for a name that differs from a tax the class has only by case, which the
     *                     refusal names.
     */
    public function addRate(TaxClass $class, string $name, int $rateMillionths, string $startsOn): Tax|Refusal
    {
        if ($startsOn < $this->days->today()) {
            return StandardRefusals::malformed(['startsOn' => 'A rate starts today or later: a price already worked out never changes.']);
        }

        return $this->database->transaction(static function () use ($class, $name, $rateMillionths, $startsOn): Tax|Refusal {
            TaxClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();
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
}
