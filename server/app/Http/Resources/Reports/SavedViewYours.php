<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

/**
 * What a saved view is to the caller (docs/design.md REP-3, SEC-10): whether they may change it, which
 * only its maker may, renaming it, sharing it or not, and removing it included.
 */
final readonly class SavedViewYours
{
    /**
     * @param  bool  $mayChange  Whether the caller may change it, as the permission function answers: true only for its maker.
     */
    public function __construct(public bool $mayChange) {}
}
