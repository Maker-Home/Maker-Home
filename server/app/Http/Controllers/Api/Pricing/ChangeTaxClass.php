<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\ChangeTaxClassRequest;
use App\Http\Resources\Pricing\TaxClass;
use App\Services\Pricing\TaxTable;
use App\Support\Pricing\TaxClassInPath;
use App\Support\Refusal;

/**
 * Set a tax class by its key, making it where there is none (docs/design.md PAY-66, PAY-72): its name,
 * whether it is taxed, and on whose advice. Switching a class to taxed takes the advice it was switched
 * on and a rate already added to it, which may start on a later day, so a taxed class never charges
 * nothing by mistake; the audit trail records who did it. A new rate is added to a class by itself, and a rate
 * already in force is never changed here.
 *
 * The tax table is kept by the treasurer's role and the system admin: `money.taxTable.manage` is for a person only
 * (PRM-14), and each change asks for a reauthentication.
 */
final readonly class ChangeTaxClass
{
    /**
     * @param  TaxTable  $table  The tax table.
     */
    public function __construct(private TaxTable $table) {}

    /**
     * Set it.
     *
     * @param  ChangeTaxClassRequest  $request  The name, whether it is taxed and the advice.
     * @param  TaxClassInPath  $taxClassKey  The class the path names.
     * @return TaxClass|Refusal A refusal: `malformed` naming `advisedBy` for a taxed class with nobody's
     *                          advice; `taxRateNeeded` for a class switched to taxed that holds no rate.
     */
    public function __invoke(ChangeTaxClassRequest $request, TaxClassInPath $taxClassKey): TaxClass|Refusal
    {
        $class = $this->table->setClass($taxClassKey->key, $request->name(), $request->taxed(), $request->advisedBy());

        return $class instanceof Refusal ? $class : TaxClass::of($class, $this->table->ratesOf($class));
    }
}
