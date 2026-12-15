<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\Services\Admin\OrganizationTime;
use App\Services\SignIn\SignedInSession;
use App\Support\Programs\ProgramGallery;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A picture of the gallery Pictures from classes on a program's page for a visitor (docs/design.md POR-8,
 * EVT-47), its own page in the public layout, which the gallery opens in the modal: the picture large and the
 * class it was taken at. A person signed in is sent on to the member's page of the picture.
 */
final readonly class ShowPublicProgramPicture
{
    /**
     * @param  ApiPool  $pool  The request's reads.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The program's page.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $session,
        private UrlGenerator $urls,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page, or the member's page of the picture for a person signed in.
     *
     * @param  string  $programId  The program's id, from the path.
     * @param  string  $sessionReviewPictureId  The picture's id, from the path.
     *
     * @throws NotFoundHttpException Where the program cannot be read whole or does not show the picture.
     */
    public function __invoke(string $programId, string $sessionReviewPictureId): Response|RedirectResponse
    {
        if ($this->session->isSignedIn()) {
            return new RedirectResponse($this->urls->route('portal.classes.picture', ['programId' => $programId, 'sessionReviewPictureId' => $sessionReviewPictureId], false), 303);
        }
        $program = $this->pool->readProgram($programId)->answer();
        $picture = $program instanceof Program ? ProgramGallery::find($program, $sessionReviewPictureId) : null;
        if (! $program instanceof Program || $picture === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('classes.picture', [
            'layout' => 'public',
            'title' => ProgramGallery::TITLE,
            'picture' => $picture,
            'public' => true,
            'caption' => ProgramGallery::caption($picture, $this->organization->zone()),
            'back' => $this->urls->route('public.classes.program', ['programId' => $programId]),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }
}
