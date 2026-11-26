<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The version of the code the frontend runs, as the commit its checkout is on (docs/design.md ADM-19), which
 * the Feedback widget sends with a report as the page's release. It is read from the checkout's own git
 * files, and not by running git, which no image that runs carries: `HEAD`, the branch it names, and the
 * packed refs. A checkout that is a linked work tree is followed to the repository that holds its refs.
 * Anything it cannot read is answered as not known, and never fails the page that asked.
 */
final readonly class CheckoutVersion
{
    /** A commit's id: forty hex digits. */
    private const string COMMIT = '/^[0-9a-f]{40}$/D';

    /**
     * @param  string  $root  The checkout's root, which holds `.git`.
     */
    public function __construct(private string $root) {}

    /**
     * The commit the checkout is on, forty hex digits; null when it cannot be read.
     */
    public function commit(): ?string
    {
        $gitDirectory = $this->gitDirectory();
        $head = $gitDirectory === null ? null : self::read($gitDirectory.'/HEAD');
        if ($gitDirectory === null || $head === null) {
            return null;
        }
        if (preg_match(self::COMMIT, $head) === 1) {
            return $head;
        }
        if (preg_match('#^ref: (refs/[A-Za-z0-9._/-]+)$#D', $head, $named) !== 1 || str_contains($named[1], '..')) {
            return null;
        }
        $common = self::read($gitDirectory.'/commondir');
        $refs = $common === null ? $gitDirectory : self::resolve($gitDirectory, $common);
        $ref = self::read($refs.'/'.$named[1]);
        if ($ref !== null) {
            return preg_match(self::COMMIT, $ref) === 1 ? $ref : null;
        }
        foreach (explode("\n", self::read($refs.'/packed-refs') ?? '') as $line) {
            $parts = explode(' ', trim($line));
            if (count($parts) === 2 && $parts[1] === $named[1] && preg_match(self::COMMIT, $parts[0]) === 1) {
                return $parts[0];
            }
        }

        return null;
    }

    /**
     * The checkout's git folder: `.git` itself, or the folder a linked work tree's `.git` file names.
     */
    private function gitDirectory(): ?string
    {
        $git = $this->root.'/.git';
        if (is_dir($git)) {
            return $git;
        }
        $pointer = self::read($git);
        if ($pointer === null || ! str_starts_with($pointer, 'gitdir: ')) {
            return null;
        }
        $directory = self::resolve($this->root, substr($pointer, strlen('gitdir: ')));

        return is_dir($directory) ? $directory : null;
    }

    /**
     * A small file's text, trimmed; null when it cannot be read.
     *
     * @param  string  $path  The file.
     */
    private static function read(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $text = file_get_contents($path, false, null, 0, 65_536);

        return $text === false ? null : trim($text);
    }

    /**
     * A path as a git file gives it, relative to a folder or absolute.
     *
     * @param  string  $from  The folder it is relative to.
     * @param  string  $path  The path.
     */
    private static function resolve(string $from, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $from.'/'.$path;
    }
}
