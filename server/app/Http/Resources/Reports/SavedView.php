<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Http\Resources\Reference;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\SavedViewResources;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A saved view (REP-3): a named set of a report's parameters, its group and its list's order, its maker's own
 * and shared with everyone who may open its list unless its maker turns that off.
 *
 * A reader is given only the parameters and the order on fields they may see for everyone, as the list
 * refuses any other ({@see SavedViewResources}).
 */
#[Example(['id' => 'Bs5kD8tL', 'reportKey' => 'membershipCounts', 'name' => 'Members by plan', 'groupBy' => null, 'parameters' => ['plan' => 'Pm3xR7cV'], 'sort' => null, 'shared' => true, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class SavedView
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $reportKey  The report it is a view of.
     * @param  string  $name  Its name.
     * @param  ?string  $groupBy  The column its rows are grouped by; null for none.
     * @param  array<string, string>  $parameters  The report's own parameters, by name: each the caller may filter on, those on a field the caller may not see for everyone left out.
     * @param  ?string  $sort  The order of the report's list; null for the list's own, and where it is on a field the caller may not see for everyone.
     * @param  bool  $shared  Whether its maker shares it with everyone who may open the report's list.
     * @param  ?Reference  $madeBy  The person who saved it; null to a caller not signed in.
     * @param  SavedViewYours  $yours  What it is to the caller. Derived.
     * @param  \DateTimeInterface  $createdAt  When it was saved.
     * @param  \DateTimeInterface  $updatedAt  When it was last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $reportKey,
        public string $name,
        public ?string $groupBy,
        public array $parameters,
        public ?string $sort,
        public bool $shared,
        #[References('person')] public ?Reference $madeBy,
        #[Derived] public SavedViewYours $yours,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a view, as a caller is given it.
     *
     * @param  array<string, string>  $parameters  Its parameters the caller is given.
     * @param  ?string  $sort  Its order, where the caller is given it.
     * @param  ?Reference  $madeBy  Its maker, where the caller is signed in or is an integration key.
     * @param  SavedViewYours  $yours  Which of its acts the caller may take.
     */
    public static function of(SavedViewRecord $view, array $parameters, ?string $sort, ?Reference $madeBy, SavedViewYours $yours): self
    {
        return new self($view->publicId(), $view->report_key, $view->name, $view->group_by, $parameters, $sort, $view->shared ?? false, $madeBy, $yours, $view->created_at, $view->updated_at);
    }
}
