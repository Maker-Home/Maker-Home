<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Pricing\SetLineTypeTaxClassRequest;
use App\Http\Resources\Pricing\TaxTable as TaxTableResource;
use App\Services\Pricing\TaxTable;
use App\Services\Pricing\TaxTableResources;
use App\Support\Pricing\LineTypeInPath;
use App\Support\Refusal;

/**
 * Put a type of invoice line in a tax class, or in none (docs/design.md PAY-65, PAY-66, PAY-72): its lines
 * are taxed from then on as that class is. Putting it in a taxed class takes the advice it was put there
 * on, which its row keeps, so its audit entry carries it. A line a thing set apart in a class of its own
 * keeps its own (PAY-67). A price already worked out keeps the taxes it was worked out with, and a line
 * already invoiced keeps the class it was priced in. A type is named only within the tax table, so the write
 * is made from the table as the caller read it (API-26), and answers the table, with its new tag.
 *
 * The tax table is kept under `money.taxClass.edit`, which the treasurer's role and the system admin hold, and
 * each change asks for a reauthentication.
 */
final readonly class SetLineTypeTaxClass
{
    /**
     * @param  TaxTable  $table  The tax table.
     * @param  TaxTableResources  $resources  The table as its read answers it.
     */
    public function __construct(private TaxTable $table, private TaxTableResources $resources) {}

    /**
     * Put it there.
     *
     * @param  SetLineTypeTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  LineTypeInPath  $lineType  The type the path names.
     * @return TaxTableResource|Refusal The table as its read gives it, with its new tag. A refusal: `unknownReference` naming `taxClassKey` for a key no class
     *                                  has; `invalidArgument` naming `advisedBy` for a taxed class with nobody's
     *                                  advice.
     */
    public function __invoke(SetLineTypeTaxClassRequest $request, LineTypeInPath $lineType): TaxTableResource|Refusal
    {
        $key = $request->taxClassKey();
        $class = $key === null ? null : $this->table->findClass($key);
        if ($key !== null && $class === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no tax class with that key.', 'taxClassKey names no tax class; set the class first.', ['taxClassKey' => 'No class has this key.']);
        }
        $row = $this->table->putTypeInClass($lineType->type, $class, $request->advisedBy());

        return $row instanceof Refusal ? $row : $this->resources->whole();
    }
}
