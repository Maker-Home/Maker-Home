<?php

/*
 * Search (docs/design.md D212): in the admin's area and in the member's, the results page the header's
 * box sends its words to, and "See all", one group's lines a page at a time. Each route tells its page
 * the area it stands in, so one page serves both, each in its own layout. The results page is also
 * answered to a POST, which the box's script sends as a person types, so the words typed travel in the
 * body, with the forgery secret, and no address holds them; Enter, and the box with script off, open the
 * page by its address, which a person may keep or share.
 */

declare(strict_types=1);

use App\ApiClient\SearchGroup;
use App\Enums\SearchArea;
use App\Http\Controllers\Search\ShowSearchGroup;
use App\Http\Controllers\Search\ShowSearchResults;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$groups = array_map(static fn (SearchGroup $group): string => $group->value, SearchGroup::cases());

foreach ([SearchArea::Admin, SearchArea::Member] as $area) {
    $prefix = $area === SearchArea::Admin ? 'admin' : 'portal';
    Route::prefix($prefix.'/search')->middleware(RequireSignIn::ALIAS)->group(function () use ($area, $groups): void {
        Route::get('/', ShowSearchResults::class)->defaults('searchArea', $area->value)->name($area->resultsRoute());
        Route::post('/', ShowSearchResults::class)->defaults('searchArea', $area->value)->name($area->resultsRoute().'.live');
        Route::get('/{searchGroupKey}', ShowSearchGroup::class)->whereIn('searchGroupKey', $groups)->defaults('searchArea', $area->value)->name($area->groupRoute());
    });
}
