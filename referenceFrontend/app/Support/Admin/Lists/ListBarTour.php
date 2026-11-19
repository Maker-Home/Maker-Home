<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\Support\Tours\Tour;
use App\Support\Tours\TourStep;

/**
 * The guided tour of the bar over an admin list (docs/design.md POR-21, ADM-1), one for every list
 * with the bar and for no list of its own: <x-list-bar> draws it, so it starts by itself the first
 * time a person opens any such list in that browser, once for them all. Each step names a control of
 * the bar by its `data-mh-tour-target`. A step whose control the bar does not draw, or does not show
 * (Filters on a wide screen, the folded pills on a phone), is left out where the tour runs. The tour
 * opens no menu, so the last step, Save view, lights Views; a list with no saved views has no such step.
 */
final readonly class ListBarTour
{
    /** The tour's name, as the browser keeps it. */
    public const string NAME = 'listBar';

    /** The tour's version. */
    public const int VERSION = 1;

    /**
     * The tour, as the bar draws it. A list with no saved views, which has no report, has no step for
     * Save view, and its Views step speaks of its built-in views alone.
     *
     * @param  bool  $savedViews  Whether the list keeps saved views, so its Views menu offers Save as new view.
     */
    public static function tour(bool $savedViews = true): Tour
    {
        $views = $savedViews
            ? new TourStep('barViews', 'Views', 'A view is a set of filters and an order. The built-in views come first, then yours and the ones others share.')
            : new TourStep('barViews', 'Views', 'A view is a set of filters. Pick one to open it.');
        $saving = $savedViews ? [new TourStep('barViews', 'Save view', 'To keep these filters and this order, open Views and press Save as new view. Save view updates the view that is open.')] : [];

        return new Tour(self::NAME, self::VERSION, [
            $views,
            new TourStep('barSearch', 'Search', 'Type what to find. Enter is the same as Apply.'),
            new TourStep('barFilters', 'Filters', 'On a phone the filters are under Filters.'),
            new TourStep('barFilter', 'A filter', 'Each filter is a menu. Pick a choice, or Any for no filter.'),
            new TourStep('barAddFilter', 'Add filter', 'The filters not on the bar are here. Pick one to add it.'),
            new TourStep('barApply', 'Apply', 'Nothing changes until you press Apply. It sends the search, the filters and the order together.'),
            new TourStep('barSort', 'Sort', 'Choose the order of the list, then press Apply.'),
            new TourStep('barClearAll', 'Clear all', 'Removes every filter and the search. The order stays.'),
            ...$saving,
        ]);
    }
}
