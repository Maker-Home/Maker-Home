<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Models\Pricing\Tax;
use App\Models\Pricing\TaxClass as TaxClassRecord;

/**
 * A class of the tax table, as the API gives it (docs/design.md PAY-66, PAY-72): whether its lines are
 * taxed, on whose advice it was set, and every rate of its taxes. Who set it is in the audit trail.
 */
final readonly class TaxClass
{
    /**
     * @param  string  $key  The key it is named by.
     * @param  string  $name  Its name.
     * @param  bool  $taxed  Whether the lines in it are taxed.
     * @param  ?string  $advisedBy  On whose advice it was set; null where nobody's was given.
     * @param  list<TaxRate>  $taxes  Every rate of its taxes, by the tax's name and then its first day.
     * @param  \DateTimeInterface  $updatedAt  When it was last set.
     */
    public function __construct(
        public string $key,
        public string $name,
        public bool $taxed,
        public ?string $advisedBy,
        public array $taxes,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a class.
     *
     * @param  TaxClassRecord  $class  The class, saved.
     * @param  list<Tax>  $rates  Its rates, in order.
     */
    public static function of(TaxClassRecord $class, array $rates): self
    {
        return new self($class->key, $class->name, $class->taxed, $class->advised_by, array_map(TaxRate::of(...), $rates), $class->updated_at);
    }
}
