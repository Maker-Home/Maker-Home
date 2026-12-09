<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Organization;

use App\ApiClient\FileAnswer;
use App\Enums\PortalIconSize;
use App\Http\Controllers\Pictures\ShowPublicPicture;
use App\Services\Links\LinkApi;
use App\Support\Portal\PortalIcon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Response;

/**
 * `GET /organization/logos/{organizationLogoId}/icon/{size}.png`: the installed portal's icon made from the
 * organization's logo, at one of the sizes the browsers ask for (docs/design.md POR-2; App\Enums\PortalIconSize).
 * Its route stands beside the logo's, outside the web group's steps, so it starts and reads no session and
 * sets no cookie, and the logo is read as {@see ShowOrganizationLogo} reads it, with the frontend's key and
 * no person's token. Each size is made when it is first asked for ({@see PortalIcon}) and kept in the
 * frontend's storage by the logo's id and the size, so a second request reads the file and asks the API
 * nothing; a logo set in place of another has an id of its own, so a kept icon never goes stale, and the
 * browser and the front may keep it for a year as they keep the logo. An unknown size, a refusal, an
 * earlier logo, and a logo that is no PNG, JPEG or WebP GD can decode are not found, with nothing kept.
 */
final readonly class ShowOrganizationLogoIcon
{
    /** The types of picture a logo may be, as the server reads them from its bytes. */
    private const array LOGO_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    /**
     * @param  LinkApi  $api  The API, called with no person's token.
     * @param  PortalIcon  $icon  Makes the icon from the logo.
     * @param  Filesystem  $icons  Where the icons made are kept, by the logo's id and the size.
     */
    public function __construct(
        private LinkApi $api,
        private PortalIcon $icon,
        private Filesystem $icons,
    ) {}

    /**
     * The icon.
     *
     * @param  string  $organizationLogoId  The logo.
     * @param  string  $size  The size, as the address names it (`192`, `512-maskable`).
     */
    public function __invoke(string $organizationLogoId, string $size): Response
    {
        $iconSize = PortalIconSize::tryFrom($size);
        if ($iconSize === null) {
            return self::notFound();
        }
        $path = $organizationLogoId.'/'.$iconSize->value.'.png';
        $kept = $this->icons->exists($path) ? $this->icons->get($path) : null;
        if ($kept !== null && $kept !== '') {
            return self::icon($kept);
        }

        $file = $this->api->client(null)->readOrganizationLogo($organizationLogoId);
        if (! $file instanceof FileAnswer || ! in_array(strtolower(trim(explode(';', $file->mediaType)[0])), self::LOGO_TYPES, true)) {
            return self::notFound();
        }
        $drawn = $this->icon->draw($file->bytes, $iconSize);
        if ($drawn === null) {
            return self::notFound();
        }
        $this->icons->put($path, $drawn);

        return self::icon($drawn);
    }

    /**
     * The icon's answer, kept for a year by the browser and the front alike.
     *
     * @param  string  $bytes  The icon's PNG bytes.
     */
    private static function icon(string $bytes): Response
    {
        return new Response($bytes, 200, ['Content-Type' => 'image/png', 'Cache-Control' => ShowPublicPicture::KEPT_PUBLIC]);
    }

    /**
     * Not found, with nothing in the answer and nothing kept.
     */
    private static function notFound(): Response
    {
        return new Response('', 404, ['Cache-Control' => 'no-store']);
    }
}
