<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/onboarding`: the list of onboarding's steps (<x-feature::onboarding.onboarding>, <x-feature::onboarding.onboarding.step>), in
 * the member's layout, with sample words: one card, two of five steps done, whose rows show between them
 * every state of a step, each mark, a row with no button, a working button, a button disabled
 * for want of the permission, one that waits on another step, and a refusal. Each working button opens
 * the kit's sample form, as there is no step's form to open here. So the card can be seen at a phone's
 * width and a desktop's, and held by the browser tests to 390 pixels and the policy, before a page is built
 * on it. The page calls no API. It is served where the component page is, and nowhere else
 * (routes/web/kit.php).
 */
final readonly class ShowOnboardingParts
{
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
     * The page.
     */
    public function __invoke(): View
    {
        $this->access->token();

        return $this->views->make('kit.onboarding', [
            'form' => $this->urls->route('kit.modal', [], false),
            'components' => $this->urls->route('kit.components', ['face' => 'portal'], false),
        ]);
    }
}
