<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\Services\Admin\OrganizationTime;
use App\Services\SignIn\SignedInSession;
use App\Support\Addresses\Addresses;
use App\Support\Programs\ProgramGallery;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /programs/{programId}/gallery/{sessionReviewPictureId}`: a picture of the gallery Pictures from
 * classes on a program's page (docs/design.md POR-8, EVT-47), its own page, which the gallery opens in the
 * modal: the picture large and the class it was taken at, with Close back to the program's page. In the
 * public layout for a visitor, with its canonical address and the caption as its sentence (POR-24), and in
 * the member's for a person signed in.
 */
final readonly class ShowProgramPicture
{
    /**
     * @param  ApiPool  $pool  The request's reads.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The picture's own address.
     * @param  Addresses  $addresses  The program's page.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $session,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     *
     * @param  string  $programId  The program's id, from the path.
     * @param  string  $sessionReviewPictureId  The picture's id, from the path.
     *
     * @throws NotFoundHttpException Where the program cannot be read whole or does not show the picture.
     */
    public function __invoke(string $programId, string $sessionReviewPictureId): Response
    {
        $signedIn = $this->session->isSignedIn();
        $program = $this->pool->readProgram($programId)->answer();
        $picture = $program instanceof Program ? ProgramGallery::find($program, $sessionReviewPictureId) : null;
        if (! $program instanceof Program || $picture === null) {
            throw new NotFoundHttpException;
        }
        $caption = ProgramGallery::caption($picture, $this->organization->zone());

        return new Response($this->views->make('classes.picture', [
            'layout' => $signedIn ? 'portal' : 'public',
            'title' => ProgramGallery::TITLE,
            'picture' => $picture,
            'public' => ! $signedIn,
            'caption' => $caption,
            'canonical' => $signedIn ? null : $this->urls->route('public.classes.picture', ['programId' => $program->id, 'sessionReviewPictureId' => $sessionReviewPictureId]),
            'description' => $caption,
            'back' => $this->addresses->program($program),
        ])->render(), 200, $signedIn ? [] : ['Cache-Control' => 'max-age=60, private']);
    }
}
