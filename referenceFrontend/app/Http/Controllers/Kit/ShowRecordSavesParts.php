<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\Steps;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /components/record/saves`: a sample record's page that is its form and is saved in several ways, as
 * a session of a run saves this session, this and the following ones, or all of them (here a class of a
 * series), in the admin's layout
 * (<x-record-head> with `saves`, public/assets/recordHead.js and public/assets/formFits.js): the form asks
 * which ones first, and the head shows the one Save of the choice, each Save held back until a field changes.
 * The form is sent to the page itself, which says which Save was pressed by the pair it sent. It calls no
 * API. It is served where the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowRecordSavesParts
{
    /** The choice of which ones take the change, which each Save sends as its pair. */
    public const string RANGE = 'range';

    /** @var array<string, string> Each choice by its value, with its words. */
    public const array RANGES = ['thisOne' => 'This class', 'following' => 'This and following classes', 'all' => 'All classes'];

    /**
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page, with the choice the last press sent, if any.
     *
     * @param  Request  $request  The request, with the pair the last Save pressed sent.
     */
    public function __invoke(Request $request): View
    {
        $sent = FormInput::query($request, self::RANGE);
        $page = $this->urls->route('kit.record.saves', [], false);

        return $this->views->make('kit.recordSaves', [
            'steps' => Steps::backAlone($this->urls->route('kit.record', [], false), 'the record parts'),
            'page' => $page,
            'sent' => $sent !== null && array_key_exists($sent, self::RANGES) ? self::RANGES[$sent] : null,
        ]);
    }
}
