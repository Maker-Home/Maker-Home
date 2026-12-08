<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Referrals;

use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/referrals/program`: the form of the referral program (docs/design.md REF-1, REF-2, OPS-9,
 * setSetting), which Edit in the head of the Referrals page's card Referral program opens in a modal, and which
 * is a page of its own with script off: Referrals on or off, the Reward, free months or credit, the Free months
 * and the Credit, each filled in from its setting with its version tag ({@see ReferralProgram}). A refused read
 * of a setting, or of the organization's currency the credit is in, is drawn in the form's place, which then
 * has no field.
 */
final readonly class ShowReferralProgram
{
    /** The form's title. */
    public const string TITLE = 'Referral program';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ReferralProgram  $program  The four settings.
     * @param  OrganizationTime  $organization  The organization, read with them for the page's frame and its currency.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ReferralProgram $program,
        private OrganizationTime $organization,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $this->program->ask();
        $this->organization->ask();
        $settings = $this->program->settings();
        $currency = $this->organization->currency();

        return new Response($this->views->make('admin.referrals.program', [
            'settings' => is_array($settings) ? $settings : null,
            'currency' => is_string($currency) ? $currency : null,
            'readRefused' => is_array($settings) || $settings === null ? (is_string($currency) ? null : $currency) : $settings,
        ])->render());
    }
}
