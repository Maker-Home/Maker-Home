<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\AddTaxRateRequest;
use App\Http\Resources\Pricing\TaxRate;
use App\Services\Pricing\TaxTable;
use App\Support\Api\StandardRefusals;
use App\Support\Pricing\TaxClassInPath;
use App\Support\Refusal;

/**
 * Add a rate of a tax to a class (docs/design.md PAY-66): the tax's name, its rate and the day it starts.
 * A rate is never edited: a new rate of the same name takes over from its own day, which is today or
 * later, so a price already worked out never changes, and a rate for a day a rate of that tax already
 * starts on corrects it, the newest being the one in force. Two names on one class are two taxes on one
 * line, and a name that differs from one the class has only by case is refused. A rate can be added to a
 * class before it is taxed.
 * Whether the rate is charged is the class's: a class that is not taxed charges none.
 *
 * The tax table is kept by the treasurer's role and the system admin: `money.taxTable.manage` is for a person only
 * (PRM-14), and each change asks for a reauthentication.
 */
final readonly class AddTaxRate
{
    /**
     * @param  TaxTable  $table  The tax table.
     */
    public function __construct(private TaxTable $table) {}

    /**
     * Add it.
     *
     * @param  AddTaxRateRequest  $request  The name, the rate and the day.
     * @param  TaxClassInPath  $taxClassKey  The class the path names.
     * @return TaxRate|Refusal A refusal: `notFound` for a key no class has; `malformed` naming `startsOn`
     *                         for a day before today, or naming `name` for a name that differs from a tax
     *                         the class has only by case.
     */
    public function __invoke(AddTaxRateRequest $request, TaxClassInPath $taxClassKey): TaxRate|Refusal
    {
        if ($taxClassKey->class === null) {
            return StandardRefusals::notFound();
        }
        $rate = $this->table->addRate($taxClassKey->class, $request->name(), $request->rateMillionths(), $request->startsOn());

        return $rate instanceof Refusal ? $rate : TaxRate::of($rate);
    }
}
