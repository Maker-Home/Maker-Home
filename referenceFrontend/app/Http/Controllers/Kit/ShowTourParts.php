<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\CurrentPerson;
use App\Support\Tours\Tour;
use App\Support\Tours\TourStep;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/tour`: the guided tour's parts (<x-tour>, <x-tour.start>), in the member's layout,
 * over the kit's sample form: a sample tour of six steps, one with no target, three on the form's
 * controls, one whose target is not on the page and one whose target is drawn hidden, so the tour
 * shows four. It starts by itself the
 * first time a browser opens the page, and Take the tour starts it again. Its version is 2, so a browser
 * that took version 1 is offered it again. The form sends to the kit's sample form, which keeps
 * nothing. So the tour can be seen at a phone's width and a desktop's, and held by the browser tests to
 * the accessibility check, 360 pixels, the keys and the policy, before a page is built on it. The
 * component page offers it (<x-tour.offer>, {@see self::tour()}). It is served where the component page is,
 * and nowhere else (routes/web/kit.php).
 */
final readonly class ShowTourParts
{
    /** The sample tour's name. */
    public const string NAME = 'kitSample';

    /** The sample tour's version. */
    public const int VERSION = 2;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private CurrentPerson $access,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The sample tour, as the page declares it and the component page offers it.
     */
    public static function tour(): Tour
    {
        return new Tour(self::NAME, self::VERSION, [
            new TourStep(null, 'A sample tour', 'Each step lights one control of the form below.'),
            new TourStep('sampleName', 'Name', 'Type the sample\'s name here.'),
            new TourStep('sampleKept', 'How long it is kept', 'Choose a week, a month or a year.'),
            new TourStep('sampleNotes', 'Notes', 'Add a note for the next person.'),
            new TourStep('sampleSave', 'Save', 'Press Save when you are done.'),
            new TourStep('sampleReset', 'Reset', 'Press Reset to start again.'),
        ]);
    }

    /**
     * The page.
     */
    public function __invoke(): View
    {
        $this->access->token();

        return $this->views->make('kit.tour', [
            'tour' => self::tour(),
            'action' => $this->urls->route('kit.modal.save', [], false),
            'components' => $this->urls->route('kit.components', ['face' => 'portal'], false),
        ]);
    }
}
