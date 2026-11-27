<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/releases/new`: the form that uploads a release (docs/design.md HW-15), a form's own
 * page that Add release in the head of the Hardware page's card Releases ({@see ListHardware}) opens in a
 * modal: Type, offering only the types that take releases, the program's file and its version. It is sent
 * to {@see UploadHardwareRelease}, and a refusal draws it again here with the type and the version put
 * back. Its fields and Upload are drawn disabled for a person who may not upload.
 */
final readonly class ShowUploadHardwareRelease
{
    /** The form's title. */
    public const string TITLE = 'Add a release';

    /**
     * @param  CurrentPerson  $access  Whether the person may upload.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('admin.hardware.uploadRelease', [
            'mayUpload' => $this->access->mayCall('uploadHardwareRelease'),
        ])->render());
    }
}
