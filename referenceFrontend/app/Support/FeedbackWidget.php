<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The Feedback widget (docs/design.md ADM-19): its two script files, the stub every page for a signed-in
 * person loads and the panel the stub fetches on the first press, taken by Composer as `carl689/feedback`
 * and served from the frontend's own address, `/feedbackWidget/`, never from the package's folder, which
 * holds more than these two. The address of each carries the stub's modification time, so a changed file is
 * fetched again and the panel is fetched with the stub's own query.
 */
final readonly class FeedbackWidget
{
    /** The address the two files are served under. */
    public const string ADDRESS = '/feedbackWidget/';

    /** The two files served, and nothing else of the package. */
    public const array FILES = ['feedback.js', 'feedbackPanel.js'];

    /** The package's folder, from the frontend's root. */
    private const string PACKAGE = 'vendor/carl689/feedback/';

    /**
     * @param  string  $root  The frontend's root, which holds its vendor folder.
     */
    public function __construct(private string $root) {}

    /**
     * Where a file of the widget is kept; null for any name but the two.
     *
     * @param  string  $file  The file's name.
     */
    public function path(string $file): ?string
    {
        return in_array($file, self::FILES, true) ? $this->root.'/'.self::PACKAGE.$file : null;
    }

    /**
     * The address of the stub, with its version; null where the package is not installed.
     */
    public function stubAddress(): ?string
    {
        $path = $this->path(self::FILES[0]);
        if ($path === null || ! is_file($path)) {
            return null;
        }

        return self::ADDRESS.self::FILES[0].'?v='.(int) filemtime($path);
    }
}
