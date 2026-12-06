<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Organization;

use App\ApiClient\FileAnswer;
use App\ApiClient\Refusal;
use App\Http\Controllers\Pictures\ShowPublicPicture;
use App\Services\Links\LinkApi;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /organization/logos/{organizationLogoId}`: the organization's logo, as anyone may see it
 * (docs/design.md OPS-9, `readOrganizationLogo`), as an item's picture is given ({@see ShowPublicPicture}).
 * Its route stands outside the web group's steps (routes/web/organizationLogos.php), so it starts and
 * reads no session and no sign-in, and its one call carries the frontend's key and no person's token,
 * whoever's browser asks ({@see LinkApi::client()} given no token). So it answers a signed-in member
 * exactly as a visitor, and it may be kept for a year by the browser and the front alike: a logo set in
 * place of another has an id of its own, so the bytes never change under one. Its bytes are given as the
 * API gave them, with the type the server read from them; only a picture of a type a page draws is
 * passed on. A refusal, an earlier logo and any other type are not found, for everyone, with nothing in
 * the answer and nothing kept.
 */
final readonly class ShowOrganizationLogo
{
    /**
     * @param  LinkApi  $api  The API, called with no person's token.
     */
    public function __construct(private LinkApi $api) {}

    /**
     * The logo.
     *
     * @param  string  $organizationLogoId  The logo.
     */
    public function __invoke(string $organizationLogoId): Response
    {
        $file = $this->api->client(null)->readOrganizationLogo($organizationLogoId);
        $type = $file instanceof FileAnswer ? self::pictureType($file) : null;
        if ($file instanceof Refusal || $type === null) {
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => ShowPublicPicture::KEPT_PUBLIC,
        ]);
    }

    /**
     * The type of picture the file is, as the server read it from its bytes; null where it is no picture
     * a page draws, or holds nothing.
     *
     * @param  FileAnswer  $file  The file the API answered.
     */
    private static function pictureType(FileAnswer $file): ?string
    {
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return in_array($type, PictureData::PICTURES, true) && $file->bytes !== '' ? $type : null;
    }
}
