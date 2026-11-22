<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\Http\Middleware\MarkCacheControl;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/{eventId}/registrations/{eventRegistrationId}/photo`: the photo of a person on a
 * class's roster (docs/design.md POR-12, MEM-13), passed on from the server
 * (`readEventRegistrationPhoto`), which decides whose it is and who may see it. It is a person's, so
 * no shared cache keeps it (`private`), and the instructor's browser asks again before using it.
 * Anything but a picture a page draws is answered as not found.
 */
final readonly class ShowRosterPhoto
{
    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The photo.
     *
     * @param  string  $eventId  The class, whose roster the photo is drawn on.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function __invoke(string $eventId, string $eventRegistrationId): Response
    {
        $file = $this->api->readEventRegistrationPhoto($eventRegistrationId);
        $type = $file instanceof FileAnswer ? strtolower(trim(explode(';', $file->mediaType)[0])) : null;
        if (! $file instanceof FileAnswer || ! in_array($type, PictureData::PICTURES, true) || $file->bytes === '') {
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline',
            'Cache-Control' => MarkCacheControl::PRIVATE,
        ]);
    }
}
