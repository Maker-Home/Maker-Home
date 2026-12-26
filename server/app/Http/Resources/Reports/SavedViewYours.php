<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Support\Contract\Example;

/**
 * What a saved view is to the caller (REP-3, SEC-10): which of its acts they may take, one flag for each
 * act's permission, as the permission function answers.
 *
 * Only its maker may.
 */
#[Example(['mayChange' => true, 'mayRemove' => true])]
final readonly class SavedViewYours
{
    /**
     * @param  bool  $mayChange  Whether the caller may change it, renaming it and sharing it or not included (`changeSavedView`).
     * @param  bool  $mayRemove  Whether the caller may remove it (`removeSavedView`).
     */
    public function __construct(public bool $mayChange, public bool $mayRemove) {}
}
