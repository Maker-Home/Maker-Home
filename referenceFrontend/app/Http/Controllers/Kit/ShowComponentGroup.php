<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\ApiClient\Item;
use App\Enums\KitGroup;
use App\Http\Controllers\Public\Classes\PublicCourseCard;
use App\Services\Purchases\DonationLinePart;
use App\Support\Admin\Face;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\ComponentSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

/**
 * `GET /components/{group}` and `GET /components/{group}/{face}`: one group's page of the kit's components
 * (App\Enums\KitGroup), in the layout of one face, one view for each group under
 * resources/views/kit/groups/. Each entry stands in the same order: its tag and name, its line, its usage,
 * its sample and where it stands in the app (<x-kit.part>). The page asks the samples (ComponentSamples)
 * only for what its own entries draw: the forms a refusal and three postings to the books, the lists a
 * list's bar and a search's line, the pages a version's text, telling a thread of messages and the
 * postings, the cards the Store's items and a course, and the flows a donation's line, whose prices, as
 * the postings' amounts, need the organization's currency, and the calendar its lines. It calls no API but
 * the reads every page makes. It is served where the overview is, and nowhere else
 * (routes/web/kit.php).
 */
final readonly class ShowComponentGroup
{
    /**
     * @param  Factory  $views  Blade.
     * @param  ComponentSamples  $samples  The sample words.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private ComponentSamples $samples,
        private UrlGenerator $urls,
    ) {}

    /**
     * The group's page in one face's layout.
     *
     * @param  string  $group  The group, a value of App\Enums\KitGroup that has a page of its own, as the route allows.
     * @param  ?string  $face  `portal` or `admin`; null for the public face.
     */
    public function __invoke(string $group, ?string $face = null): View|Response
    {
        $shown = KitGroup::from($group);
        $here = $this->urls->route('kit.group', $face === null ? ['group' => $group] : ['group' => $group, 'face' => $face], false);
        $samples = match ($shown) {
            KitGroup::Forms => $this->withPostings(['refusal' => $this->samples->refusal()]),
            KitGroup::Lists => ['bar' => $this->samples->listBar($here), 'searchLine' => $this->samples->searchLine(), 'today' => $this->samples->today()],
            KitGroup::Pages => ['versionBody' => $this->samples->versionBody()],
            KitGroup::Telling => $this->withPostings(['messages' => $this->samples->messages()]),
            KitGroup::Flows => $this->flows($here),
            KitGroup::Calendar => ['today' => $this->samples->today(), 'events' => $this->samples->events($here), 'busyTimes' => $this->samples->busyTimes()],
            KitGroup::Cards => $this->cards($here),
            default => [],
        };
        if ($samples instanceof ShownRefusal) {
            return new Response($this->views->make('errors.5xx')->render(), Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $view = match ($shown) {
            KitGroup::Start => 'kit.groups.start',
            KitGroup::Pages => 'kit.groups.pages',
            KitGroup::Lists => 'kit.groups.lists',
            KitGroup::Forms => 'kit.groups.forms',
            KitGroup::Cards => 'kit.groups.cards',
            KitGroup::Telling => 'kit.groups.telling',
            KitGroup::Navigation => 'kit.groups.navigation',
            KitGroup::Flows => 'kit.groups.flows',
            KitGroup::Calendar => 'kit.groups.calendar',
            KitGroup::InPlace => throw new \LogicException('Acting in place is the kit\'s page of the parts that act in place, which its route serves.'),
        };

        return $this->views->make($view, [
            'group' => $shown,
            'face' => Face::from($face ?? Face::Public->value),
            ...$samples,
        ]);
    }

    /**
     * What the cards' page draws: two items of the Store and the picture of the first, and a course's tile,
     * or the refusal of the page where the organization's currency, which their prices are in, cannot be read.
     *
     * @param  string  $here  The page's own path, where the course's tile leads.
     * @return array{items: list<Item>, itemPicture: string, course: PublicCourseCard}|ShownRefusal
     */
    private function cards(string $here): array|ShownRefusal
    {
        $currency = $this->samples->currency();
        if ($currency instanceof ShownRefusal) {
            return $currency;
        }

        return ['items' => $this->samples->items($currency), 'itemPicture' => $this->samples->itemPicture(), 'course' => $this->samples->courseTile($here, $currency)];
    }

    /**
     * A page's samples with the postings to the books beside them, or the refusal of the page where the
     * organization's currency, which their amounts are in, cannot be read.
     *
     * @param  array<string, mixed>  $samples  The page's other samples.
     * @return array<string, mixed>|ShownRefusal
     */
    private function withPostings(array $samples): array|ShownRefusal
    {
        $currency = $this->samples->currency();
        if ($currency instanceof ShownRefusal) {
            return $currency;
        }

        return [...$samples, 'postings' => $this->samples->postings($currency)];
    }

    /**
     * What the flows' page draws: a donation's line sending to the page, and the currency of the credit's
     * amounts, or the refusal of the page where the organization's currency cannot be read.
     *
     * @param  string  $here  The page's own path, where the donation's forms send.
     * @return array{donation: DonationLinePart, currency: string}|ShownRefusal
     */
    private function flows(string $here): array|ShownRefusal
    {
        $currency = $this->samples->currency();
        if ($currency instanceof ShownRefusal) {
            return $currency;
        }

        return ['donation' => $this->samples->donationLine($here), 'currency' => $currency];
    }
}
