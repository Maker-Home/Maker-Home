<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Models\Reports\SavedView as SavedViewRecord;
use App\Support\PublicId;

/**
 * A saved view (docs/design.md REP-3): the caller's own named set of a report's parameters.
 */
final readonly class SavedView
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $reportKey  The report it is a view of.
     * @param  string  $name  Its name.
     * @param  ?string  $groupBy  The column its rows are grouped by; null for none.
     * @param  array<string, string>  $parameters  The report's own parameters, by name.
     * @param  \DateTimeInterface  $createdAt  When it was saved.
     * @param  \DateTimeInterface  $updatedAt  When it was last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $reportKey,
        public string $name,
        public ?string $groupBy,
        public array $parameters,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a view.
     *
     * @param  SavedViewRecord  $view  The view.
     */
    public static function of(SavedViewRecord $view): self
    {
        $parameters = [];
        foreach ($view->parameters as $name => $value) {
            $parameters[(string) $name] = (string) $value;
        }

        return new self($view->publicId(), $view->report_key, $view->name, $view->group_by, $parameters, $view->created_at, $view->updated_at);
    }
}
