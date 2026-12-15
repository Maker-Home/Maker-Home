<?php

declare(strict_types=1);

namespace App\Http\Resources\Lists;

use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\RecordKey;

/**
 * A record beside another in a list (docs/design.md ADM-1, R526): its id, or its key where the record is named
 * by its key, and its name as the list shows it. It is given only where the caller may be given the record.
 *
 * A neighbor is made from the record's public id, or from its checked key ({@see RecordKey}) where its type
 * has no public id, so neither a database id nor a name can stand as its id.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class ListNeighbor
{
    /** @var string The record's id, or its key where the list's records are named by their keys, as a profile field is. */
    public string $id;

    /**
     * @param  PublicId|RecordKey  $id  The record's id, or its key where its type is named by a key.
     * @param  string  $name  What the list calls it: a person's name, the name of a membership's holder, a session's title, a program's name, an invoice's or a payment's short reference, the payer's name and the amount of a refund, a charge or a dispute, the payer's name and what is affected of a case of a failed payment, the amount of an order to pay credit out, or the name of a blocked person and the session they missed.
     */
    public function __construct(
        PublicId|RecordKey $id,
        public string $name,
    ) {
        $this->id = $id->value;
    }
}
