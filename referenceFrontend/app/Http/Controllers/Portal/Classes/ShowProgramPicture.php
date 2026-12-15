<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Programs\ProgramGallery;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A picture of the gallery Pictures from classes on a program's page in the portal (docs/design.md POR-8,
 * EVT-47), its own page, which the gallery opens in the modal: the picture large and the class it was taken at.
 */
final readonly class ShowProgramPicture
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     * @param  UrlGenerator  $urls  The program's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Factory $views,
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
        $this->access->token();
        $program = $this->pool->readProgram($programId)->answer();
        $picture = $program instanceof Program ? ProgramGallery::find($program, $sessionReviewPictureId) : null;
        if (! $program instanceof Program || $picture === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('classes.picture', [
            'layout' => 'portal',
            'title' => ProgramGallery::TITLE,
            'picture' => $picture,
            'public' => false,
            'caption' => ProgramGallery::caption($picture, $this->organization->zone()),
            'back' => $this->urls->route('portal.classes.program', ['programId' => $programId]),
        ])->render());
    }
}
