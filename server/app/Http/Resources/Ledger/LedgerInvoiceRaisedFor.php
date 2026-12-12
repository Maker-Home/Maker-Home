<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The person an invoice was raised for, with the legal name the invoice keeps of them (docs/design.md
 * MEM-13, SEC-10, PAY-5). It is a record of that person, not of whoever pays the invoice now: a
 * household's invoice is paid by the household's present payer, who may be someone else. So it is given
 * only to a caller who may see the profile of the person it was raised for, and is otherwise left out
 * whole.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'legalName' => 'Example Legal Name'])]
final readonly class LedgerInvoiceRaisedFor implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The person the invoice was raised for.
     * @param  string  $legalName  Their legal name as it was when the invoice was made, which the invoice keeps unchanged; for an invoice made before the name was kept, their legal name as it is now.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public string $legalName,
    ) {}

    /**
     * The person it was raised for.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->id;
    }
}
