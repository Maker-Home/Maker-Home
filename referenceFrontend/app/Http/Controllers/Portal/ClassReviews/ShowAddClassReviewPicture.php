<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\ClassReviews;

use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\ClassReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page of its own of Add picture on the person's page of their review (docs/design.md EVT-47), which the
 * card's Add opens in the modal, or as a page of its own with script off: the form of one picture field.
 */
final readonly class ShowAddClassReviewPicture
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  OrganizationTime  $organization  The organization's name, which the grant names.
     * @param  IdempotencyKeys  $keys  The key the form sends, kept across a refusal.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The review's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last press left.
     * @param  string  $eventRegistrationId  The registration, from the path.
     * @param  string  $classReviewId  Its review, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId, string $classReviewId): Response
    {
        $this->access->token();
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('classReviews.addPicture', [
            'layout' => 'portal',
            'grant' => ClassReviewPictureWords::grant($this->organization->name()),
            'key' => $this->keys->forForm($request, ClassReviewPictureWords::FORM),
            'action' => $this->urls->route('portal.classReview.pictures.add', ['eventRegistrationId' => $eventRegistrationId, 'classReviewId' => $classReviewId]),
            'back' => $this->urls->route('portal.classReview.show', ['eventRegistrationId' => $eventRegistrationId]),
            'refusal' => $faults->refusalFor(ClassReviewPictureWords::FORM),
            'fileFault' => $faults->fieldFor(ClassReviewPictureWords::FORM, ClassReviewPictureWords::FILE_FIELD),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
