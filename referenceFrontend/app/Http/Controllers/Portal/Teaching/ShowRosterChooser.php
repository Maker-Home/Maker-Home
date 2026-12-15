<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingSessions;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\TaughtSessionLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/roster`: which roster to open, asked by Roster in the Utilities card of the home
 * (docs/design.md POR-22, POR-12) where the person does not teach exactly one class today. A page of its
 * own that opens in the modal: the classes the person teaches as the page of classes lists them
 * ({@see TeachingSessions::classes()}), today's first, then by the next to start, then those over whose
 * attendance is not submitted, the latest first, each opening its roster. The practice class (EVT-48) is
 * listed last, where the server lists it. For none, "No classes to teach"; a refusal of the list in the
 * server's words.
 */
final readonly class ShowRosterChooser
{
    /** The page's title. */
    public const string TITLE = 'Roster';

    /**
     * @param  TeachingSessions  $classes  The classes the person teaches.
     * @param  UrlGenerator  $urls  The way back.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private TeachingSessions $classes,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $classes = $this->classes->classes();
        if (is_array($classes)) {
            $classes = [...array_filter($classes, static fn (TaughtSessionLine $class): bool => ! $class->practice), ...array_filter($classes, static fn (TaughtSessionLine $class): bool => $class->practice)];
        }

        return new Response($this->views->make('portal.teaching.rosterChooser', [
            'title' => self::TITLE,
            'classes' => $classes instanceof ShownRefusal ? [] : $classes,
            'refusal' => $classes instanceof ShownRefusal ? $classes : null,
            'back' => $this->urls->route('portal.home'),
        ])->render());
    }
}
