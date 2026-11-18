<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Enums\AuditClass;
use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Support\InstructorPay\PayTerms;
use App\Support\Memberships\Money;

/**
 * The columns a pay arrangement keeps its terms in (docs/design.md INS-3), which a course's and a class's
 * share: the type and what it needs, every other column null.
 *
 * @property string $type
 * @property ?int $amount In minor units; null for a type that states none.
 * @property ?string $currency With the amount; null with it.
 * @property ?string $per What a set amount is for; null for any other type.
 * @property ?string $hours Which hours are counted; null for any other type.
 * @property ?int $percent The percent of the fees; null for any other type.
 * @property ?bool $materials_fee_counts Whether the materials fee counts; null for any other type.
 */
trait KeepsPayTerms
{
    /** The columns of the terms. */
    public const array TERM_COLUMNS = ['type', 'amount', 'currency', 'per', 'hours', 'percent', 'materials_fee_counts'];

    /**
     * The terms as kept.
     */
    public function terms(): PayTerms
    {
        return new PayTerms(
            PayArrangementType::from($this->type),
            $this->amount === null || $this->currency === null ? null : new Money($this->amount, $this->currency),
            $this->per === null ? null : FlatPayPer::from($this->per),
            $this->hours === null ? null : PaidHours::from($this->hours),
            $this->percent,
            $this->materials_fee_counts,
        );
    }

    /**
     * Keep terms in place of those kept.
     *
     * @param  PayTerms  $terms  The terms.
     */
    public function keep(PayTerms $terms): void
    {
        foreach ($terms->columns() as $column => $value) {
            $this->setAttribute($column, $value);
        }
    }

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @param  list<string>  $others  The model's other columns.
     * @return array<string, AuditClass>
     */
    private static function ordinary(array $others): array
    {
        $classes = [];
        foreach (['public_id', ...$others, ...self::TERM_COLUMNS, 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * The terms' PHP types.
     *
     * @return array<string, string>
     */
    private static function termCasts(): array
    {
        return [
            'amount' => 'integer',
            'percent' => 'integer',
            'materials_fee_counts' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
