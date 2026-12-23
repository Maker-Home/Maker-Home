<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/releases/new`: the form that uploads a release, a form's own page that the Hardware
 * page's Releases opens in a modal: the type, among those that take releases, the program's file and its
 * version (HW-15).
 *
 * A refusal draws it again with the type and the version put back. Its fields and Upload are drawn disabled
 * for a person who may not upload.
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
