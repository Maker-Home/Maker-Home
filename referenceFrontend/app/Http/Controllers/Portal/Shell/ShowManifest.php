<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Shell;

use App\ApiClient\ApiClient;
use App\ApiClient\Organization;
use App\ApiClient\OrganizationLogo;
use App\ApiClient\UnexpectedAnswer;
use App\Enums\PortalIconSize;
use App\Support\Portal\PortalShell;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Response;
use Psr\Log\LoggerInterface;

/**
 * `GET /portal/manifest.webmanifest`: the portal's web manifest, so a phone installs it to the home
 * screen and opens it full screen with its own icon (docs/design.md POR-2). The name is what the
 * organization calls itself (`readOrganization`), and where the API does not answer it the system's own
 * name; the short name, written under the icon, is made from it ({@see PortalShell::shortName()}). Where
 * the organization has a logo, the icons are made from it (routes/web/organizationLogos.php): a 192 and a
 * 512 for any use, and a 512 whose logo stands inside the safe zone for a launcher that masks its icons;
 * where it has none, they are generic ones of the project's own, which name no organization. It carries a
 * description, the language, and one shortcut, to the badge page, which a long press on the icon offers
 * (POR-4). The splash screen and the status bar take the kit's light surface colour; every page's head
 * names the dark one beside it, which the status bar takes in the dark theme.
 *
 * A browser fetches the manifest with no cookie, so it is answered to anyone and reads nothing of a
 * person; it is a route of the frontend, not a site file, so it carries the policy headers.
 */
final readonly class ShowManifest
{
    /** The name when the organization's cannot be read: the system's own. */
    public const string FALLBACK_NAME = 'MakerHome';

    /** The type a web manifest is served as. */
    public const string CONTENT_TYPE = 'application/manifest+json';

    /** The address the installed portal opens at and the addresses it keeps as its own. */
    public const string START = '/portal';

    /**
     * @param  ApiClient  $api  The API, for the organization's name and logo.
     * @param  PortalShell  $shell  The icons.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     * @param  UrlGenerator  $urls  The addresses of the icons and the badge page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalShell $shell,
        private LoggerInterface $log,
        private UrlGenerator $urls,
    ) {}

    /**
     * The manifest.
     */
    public function __invoke(): Response
    {
        $organization = $this->organization();
        $name = $organization !== null && trim($organization->name) !== '' ? $organization->name : self::FALLBACK_NAME;
        $logo = $organization?->logo;
        $icons = $logo !== null ? $this->logoIcons($logo) : $this->shell->manifestIcons();
        $manifest = [
            'id' => self::START,
            'name' => $name,
            'short_name' => PortalShell::shortName($name),
            'description' => 'Your membership, badge, classes and payments at '.$name.'.',
            'lang' => 'en',
            'dir' => 'ltr',
            'start_url' => self::START,
            'scope' => self::START,
            'display' => 'standalone',
            'background_color' => PortalShell::LIGHT_SURFACE,
            'theme_color' => PortalShell::LIGHT_SURFACE,
            'icons' => $icons,
            'shortcuts' => [['name' => 'Badge', 'url' => $this->urls->route('portal.badge', [], false), 'icons' => [$icons[0]]]],
        ];

        return new Response((string) json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, ['Content-Type' => self::CONTENT_TYPE]);
    }

    /**
     * The icons made from the organization's logo, as a web manifest lists them: the 192 first, which the
     * badge's shortcut names too.
     *
     * @param  OrganizationLogo  $logo  The logo.
     * @return list<array{src: string, sizes: string, type: string, purpose: string}>
     */
    private function logoIcons(OrganizationLogo $logo): array
    {
        $icon = fn (PortalIconSize $size, string $purpose): array => [
            'src' => $this->urls->route('organization.logo.icon', ['organizationLogoId' => $logo->id, 'size' => $size->value], false),
            'sizes' => $size->side().'x'.$size->side(),
            'type' => 'image/png',
            'purpose' => $purpose,
        ];

        return [$icon(PortalIconSize::Small, 'any'), $icon(PortalIconSize::Large, 'any'), $icon(PortalIconSize::Maskable, 'maskable')];
    }

    /**
     * The organization, for its name and its logo.
     *
     * @return ?Organization Null when the API refused or answered what the client cannot read.
     */
    private function organization(): ?Organization
    {
        try {
            $organization = $this->api->readOrganization();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The organization could not be read for the manifest', ['reason' => $failure->getMessage()]);

            return null;
        }

        return $organization instanceof Organization ? $organization : null;
    }
}
