<?php

declare(strict_types=1);

namespace App\Http\Resources\Services;

use App\Enums\Memberships\PlanTerm;
use App\Http\Resources\Memberships\Money;
use App\Models\Services\ServiceTerm as ServiceTermRecord;
use App\Support\PublicId;

/**
 * One term an extra service is offered on, as the API gives it (docs/design.md SVC-1, SVC-3): its length
 * and the price of one term of it. Its id is what a price is asked by, with the type `serviceTerm`.
 */
final readonly class ServiceTerm
{
    /**
     * @param  PublicId  $id  The term's id.
     * @param  PlanTerm  $term  Its length.
     * @param  Money  $price  The price of one term of that length, before any discount and before tax.
     * @param  bool  $offered  Whether the service may be taken on it now; a term taken off is kept, since a
     *                         holding may name it.
     */
    public function __construct(
        public PublicId $id,
        public PlanTerm $term,
        public Money $price,
        public bool $offered,
    ) {}

    /**
     * The answer for a term.
     *
     * @param  ServiceTermRecord  $term  The term, saved.
     */
    public static function of(ServiceTermRecord $term): self
    {
        return new self($term->publicId(), $term->term, Money::of($term->price()), $term->offered);
    }
}
