<?php

declare(strict_types=1);

namespace App\Http\Resources\Pages;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * Who a page is for, as the API gives it (docs/design.md CNT-1, CNT-2): a set of people and, for a set
 * that names one, the plan or role it names. A page for everyone has no audience.
 */
final readonly class PageAudience
{
    /**
     * @param  PeopleSetKey  $set  The set of people the page is shown to.
     * @param  ?string  $recordId  The id of the plan or role the set names; null for a set that names none.
     */
    public function __construct(
        public PeopleSetKey $set,
        public ?string $recordId,
    ) {}

    /**
     * The answer for an audience; null for everyone.
     *
     * @param  ?PeopleSetChoice  $audience  The audience.
     */
    public static function of(?PeopleSetChoice $audience): ?self
    {
        return $audience === null ? null : new self($audience->key, $audience->recordId);
    }
}
