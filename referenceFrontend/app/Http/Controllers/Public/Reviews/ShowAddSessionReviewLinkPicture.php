<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Reviews;

use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\SessionReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page of its own of Add picture on the page a review's link opens (docs/design.md EVT-47), which the
 * card's Add opens in the modal, or as a page of its own with script off: the form of one picture field, in the public layout. Its press finds the
 * link's token as the review's page does.
 */
final readonly class ShowAddSessionReviewLinkPicture
{
    /**
     * @param  OrganizationTime  $organization  The organization's name, which the grant names.
     * @param  IdempotencyKeys  $keys  The key the form sends, kept across a refusal.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The review's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page, which keeps nothing.
     *
     * @param  Request  $request  The request, with what the last press left.
     * @param  string  $sessionReviewId  The review the link is for.
     */
    public function __invoke(Request $request, string $sessionReviewId): Response
    {
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('reviews.addPicture', [
            'layout' => 'public',
            'grant' => SessionReviewPictureWords::grant($this->organization->name()),
            'key' => $this->keys->forForm($request, SessionReviewPictureWords::FORM),
            'action' => $this->urls->route('sessionReviewLinks.pictures.add', ['sessionReviewId' => $sessionReviewId], false),
            'back' => $this->urls->route('sessionReviewLinks.show', ['sessionReviewId' => $sessionReviewId], false),
            'refusal' => $faults->refusalFor(SessionReviewPictureWords::FORM),
            'fileFault' => $faults->fieldFor(SessionReviewPictureWords::FORM, SessionReviewPictureWords::FILE_FIELD),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
