<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Shell;

use App\ApiClient\ApiClient;
use App\ApiClient\Organization;
use App\ApiClient\UnexpectedAnswer;
use App\Support\Portal\PortalShell;
use Illuminate\Http\Response;
use Psr\Log\LoggerInterface;

/**
 * `GET /portal/manifest.webmanifest`: the portal's web manifest, so a phone installs it to the home
 * screen and opens it full screen with its own icon (docs/design.md POR-2). The name is what the
 * organization calls itself (`readOrganization`), and where the API does not answer it the system's own
 * name. The icons are generic ones of the project's own, which name no organization. It names no colour
 * of its own, so the installed portal shows the theme the person chose, as every page does.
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
     * @param  ApiClient  $api  The API, for the organization's name.
     * @param  PortalShell  $shell  The icons.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private ApiClient $api,
        private PortalShell $shell,
        private LoggerInterface $log,
    ) {}

    /**
     * The manifest.
     */
    public function __invoke(): Response
    {
        $name = $this->organizationName() ?? self::FALLBACK_NAME;
        $manifest = [
            'id' => self::START,
            'name' => $name,
            'short_name' => $name,
            'start_url' => self::START,
            'scope' => self::START,
            'display' => 'standalone',
            'icons' => $this->shell->manifestIcons(),
        ];

        return new Response((string) json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, ['Content-Type' => self::CONTENT_TYPE]);
    }

    /**
     * What the organization calls itself.
     *
     * @return ?string Null when the API refused or answered what the client cannot read.
     */
    private function organizationName(): ?string
    {
        try {
            $organization = $this->api->readOrganization();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The organization could not be read for the manifest', ['reason' => $failure->getMessage()]);

            return null;
        }

        return $organization instanceof Organization && $organization->name !== '' ? $organization->name : null;
    }
}
