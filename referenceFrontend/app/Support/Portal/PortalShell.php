<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * The files of the portal's installable, offline shell (docs/design.md POR-2, POR-3, ACC-28;
 * docs/codingStandards.md, JavaScript): the portal's own script, the badge's script and the QR code
 * encoder it draws with, the service worker's source, the generic icons, and the version that ties the
 * service worker to what it keeps.
 *
 * Every file's address carries its modification time, so a changed file is fetched again. The version is
 * the newest modification time among the files the two generic pages, the offline page and the badge
 * page, are made of, their views included, and it
 * travels in the service worker's own address: a changed shell is a new address, so the browser installs
 * the worker again, and the worker keeps that version's files under a name of its own and drops the last.
 */
final readonly class PortalShell
{
    /** The portal's own script, which every portal page loads. */
    public const string SCRIPT = 'assets/portal/portal.js';

    /** The badge's script, which every signed-in portal page and the badge page load. */
    public const string BADGE_SCRIPT = 'assets/portal/badge.js';

    /** The offer to add the portal to the home screen, which every portal page but the offline page loads. */
    public const string INSTALL_SCRIPT = 'assets/portal/install.js';

    /** The QR code encoder the badge page draws the code with, committed as its package publishes it. */
    public const string ENCODER = 'assets/vendor/qrcode-generator/qrcode.js';

    /** The service worker's source, which `/portal/serviceWorker.js` answers. */
    public const string WORKER = 'assets/portal/serviceWorker.js';

    /** The icons, by the sizes a manifest names, each a file of the project's own that names no organization. */
    public const array ICONS = [
        '192x192' => 'assets/portal/icon-192.png',
        '512x512' => 'assets/portal/icon-512.png',
        'any' => 'assets/portal/icon.svg',
    ];

    /**
     * The kit's light surface colour, the light value of `--tblr-body-bg` in the kit's stylesheet
     * (`oklch(98.51% 0 0deg)`) as a hex colour: the fill of the icons made from the logo, the installed
     * portal's splash screen, and the status bar in the light theme (docs/design.md POR-2).
     */
    public const string LIGHT_SURFACE = '#fafafa';

    /** The kit's dark surface colour, the dark value of `--tblr-body-bg` (`oklch(20.46% 0 0deg)`) as a hex colour: the status bar in the dark theme. */
    public const string DARK_SURFACE = '#171717';

    /** The most characters a name may have to be its own short name, the one written under the icon. */
    public const int SHORT_NAME_MOST = 12;

    /** The kit's files and the frontend's own stylesheet, which every page loads and the worker keeps. */
    public const array PAGE_ASSETS = ['assets/vendor/tabler/tabler.min.css', 'assets/app.css', 'assets/vendor/tabler/tabler.min.js'];

    /** The views the offline page is made of, under the views folder. */
    public const array OFFLINE_VIEWS = ['portal/shell/offline.blade.php', 'components/layouts/portal.blade.php', 'components/layouts/page.blade.php', 'components/badge-button.blade.php'];

    /** The views the badge page is made of, under the views folder, beyond the page shell. */
    public const array BADGE_VIEWS = ['portal/badge/show.blade.php', 'components/layouts/badge.blade.php'];

    /**
     * @param  string  $publicPath  The frontend's public folder.
     * @param  string  $viewsPath  The frontend's views folder.
     */
    public function __construct(
        private string $publicPath,
        private string $viewsPath,
    ) {}

    /**
     * A file's address under the public folder, with its modification time.
     *
     * @param  string  $asset  The file, under the public folder (`assets/portal/portal.js`).
     */
    public function addressOf(string $asset): string
    {
        return '/'.$asset.'?v='.(int) filemtime($this->publicPath.'/'.$asset);
    }

    /**
     * The version of the shell: the newest modification time of its files.
     */
    public function version(): string
    {
        $files = [
            ...array_map(fn (string $asset): string => $this->publicPath.'/'.$asset, [self::SCRIPT, self::BADGE_SCRIPT, self::ENCODER, self::WORKER, ...array_values(self::ICONS), ...self::PAGE_ASSETS]),
            ...array_map(fn (string $view): string => $this->viewsPath.'/'.$view, [...self::OFFLINE_VIEWS, ...self::BADGE_VIEWS]),
        ];

        return (string) max(array_map(static fn (string $file): int => (int) filemtime($file), $files));
    }

    /**
     * The service worker's address, which carries the shell's version.
     *
     * @param  string  $path  The worker's route, as the frontend serves it.
     */
    public function workerAddress(string $path): string
    {
        return $path.'?v='.$this->version();
    }

    /**
     * The service worker's source.
     *
     * @throws \RuntimeException When the file cannot be read, which the frontend's own tree always holds.
     */
    public function workerSource(): string
    {
        $source = file_get_contents($this->publicPath.'/'.self::WORKER);
        if ($source === false) {
            throw new \RuntimeException('The portal\'s service worker could not be read from '.self::WORKER.'.');
        }

        return $source;
    }

    /**
     * The icons as a web manifest lists them.
     *
     * @return list<array{src: string, sizes: string, type: string, purpose: string}>
     */
    public function manifestIcons(): array
    {
        $icons = [];
        foreach (self::ICONS as $sizes => $asset) {
            $icons[] = [
                'src' => $this->addressOf($asset),
                'sizes' => (string) $sizes,
                'type' => str_ends_with($asset, '.svg') ? 'image/svg+xml' : 'image/png',
                'purpose' => 'any',
            ];
        }

        return $icons;
    }

    /**
     * The installed portal's short name, the one written under its icon (docs/design.md POR-2): the name
     * itself where it has twelve characters or fewer, else the first letter of each of its words in upper
     * case, the words being split on spaces.
     *
     * @param  string  $name  The organization's name.
     */
    public static function shortName(string $name): string
    {
        $name = trim($name);
        if (mb_strlen($name) <= self::SHORT_NAME_MOST) {
            return $name;
        }
        $words = array_filter(explode(' ', $name), static fn (string $word): bool => $word !== '');

        return mb_strtoupper(implode('', array_map(static fn (string $word): string => mb_substr($word, 0, 1), $words)));
    }
}
