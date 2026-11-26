<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A row of a list a pager's test writes in the statement itself ({@see ListedRows}), so a test pages a
 * model whose moment is a date and time, as most lists' are, without a table of its own.
 *
 * @property int $id
 * @property CarbonImmutable $at
 * @property string $name
 */
#[Table('listed')]
final class ListedRow extends Model
{
    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return ['id' => 'integer', 'at' => 'immutable_datetime'];
    }
}
