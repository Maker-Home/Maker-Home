<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\Http\Controllers\Portal\Documents\ShowDocumentFile;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /events/{eventId}/instructors/{personId}/photo`: the photo an instructor of an event gave, as a
 * class's page draws it beside their name (docs/design.md EVT-11, MEM-13, `readEventInstructorPhoto`).
 * One call, as the signed-in person where there is one and as a visitor otherwise, so the server alone
 * decides who is given it. Its bytes are given as the API gave them, with the type the server read from
 * them, as an attachment that is not kept along the way, as a page's file is
 * ({@see ShowDocumentFile}). A refusal, and any file that is no picture a
 * page draws, are not found, with nothing in the answer.
 */
final readonly class ShowInstructorPhoto
{
    /** How the answer is kept along the way: never, since it is a person's photo. */
    public const string KEPT = 'no-store, private';

    /**
     * @param  ApiClient  $api  The API, as the signed-in person or as a visitor.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The photo.
     *
     * @param  string  $eventId  The event.
     * @param  string  $personId  One of its instructors.
     */
    public function __invoke(string $eventId, string $personId): Response
    {
        $file = $this->api->readEventInstructorPhoto($eventId, $personId);
        $type = $file instanceof FileAnswer ? PictureData::typeOf($file) : null;
        if (! $file instanceof FileAnswer || $type === null) {
            return new Response('', 404, ['Cache-Control' => self::KEPT]);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => self::KEPT,
        ]);
    }
}
