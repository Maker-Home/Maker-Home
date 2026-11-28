<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Support\Admin\Lists\Steps;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/record`: a sample record's page that stands in sections and is no form, in the admin's
 * layout (<x-record-head>, <x-record-section>, public/assets/recordHead.js): the head with Back, the
 * record's title and its status, a section's link with a word beside it, the page's one main act in Save's
 * place, Record a payment, which opens the kit's sample form in the modal, and More with the record's other acts; under it two sections of
 * cards, and a link to the sample of a page that is its form and is saved in several ways. A record's page in sections with no tabs is a page of its own, since the component page shows
 * tabs (docs/codingStandards.md, Pages: no page has both). It calls no API. It is served where the
 * component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowRecordParts
{
    /**
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        $components = $this->urls->route('kit.components', ['face' => 'admin'], false);

        return $this->views->make('kit.record', [
            'steps' => Steps::backAlone($components, 'the components'),
            'components' => $components,
            'act' => $this->urls->route('kit.modal', [], false),
            'saves' => $this->urls->route('kit.record.saves', [], false),
        ]);
    }
}
