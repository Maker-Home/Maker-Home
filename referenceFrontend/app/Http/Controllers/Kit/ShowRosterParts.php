<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\CurrentPerson;
use App\Services\Sessions\RosterActions;
use App\Support\Kit\ComponentSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/roster`: the roster's parts, in the member's layout, with sample words: the scan
 * panel closed, open with a stand-in for the camera's view, and open under an answer in each of its
 * three tones; the roster in its groups, its row in each state, not here yet, with guests, with
 * something not signed yet, with a photo, a no-show, waiting to sign, here with guests all or some, late,
 * left early, with Mark completed and Completed, and with marks that can no longer be changed; and a
 * person's sheet, which each row's More opens, taken from this page. Under the samples, a
 * live scan panel: the teaching card's own, with its script, whose form sends to an address of the kit
 * that answers as the card does to a code accepted, or to one too early (SendScanSample). So the parts can be seen at a phone's width and a desktop's, and
 * held by the browser tests to the accessibility check, 360 pixels and the policy, before a page is
 * built on them. The panel's button opens nothing, and each row's forms send to this page's
 * own address, which keeps nothing and comes back here (SendRosterSample). It is served where the
 * component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowRosterParts
{
    /** The part a scan of the live scan panel redraws: the panel, with its answer. */
    public const string SCAN = 'liveScanPart';

    /** The sample photo: a plain picture of a head and shoulders, drawn inline so it needs no file. */
    private const string PHOTO = 'data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2096%2096%22%3E%3Crect%20width%3D%2296%22%20height%3D%2296%22%20fill%3D%22%235b6f86%22%2F%3E%3Ccircle%20cx%3D%2248%22%20cy%3D%2238%22%20r%3D%2218%22%20fill%3D%22%23c9d3de%22%2F%3E%3Cpath%20d%3D%22M14%2096c4-22%2018-32%2034-32s30%2010%2034%2032z%22%20fill%3D%22%23c9d3de%22%2F%3E%3C%2Fsvg%3E';

    /** The sample photo's width and height, in pixels. */
    private const int PHOTO_SIZE = 96;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  Factory  $views  Blade.
     * @param  ComponentSamples  $samples  Now, in the organization's time zone.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  RosterActions  $actions  The answer to the live panel's last code.
     */
    public function __construct(
        private CurrentPerson $access,
        private Factory $views,
        private ComponentSamples $samples,
        private UrlGenerator $urls,
        private RosterActions $actions,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        $this->access->token();
        $scanned = $this->actions->scanned();

        return $this->views->make('kit.roster', [
            'arrived' => $this->samples->today()->modify('-25 minutes'),
            'send' => $this->urls->route('kit.roster.send', [], false),
            'more' => $this->urls->route('kit.roster', [], false).'#sampleSheet',
            'code' => $this->urls->route('kit.roster', [], false).'#codeParts',
            'photo' => self::PHOTO,
            'photoSize' => self::PHOTO_SIZE,
            'photoHref' => $this->urls->route('kit.roster', [], false).'#samplePhoto',
            'components' => $this->urls->route('kit.components', [], false),
            'scan' => ['action' => $this->urls->route('kit.roster.scan', [], false), 'answer' => $scanned['answer'] ?? null, 'tone' => $scanned['tone'] ?? null, 'early' => $scanned['tooEarly'] ?? false],
        ]);
    }
}
