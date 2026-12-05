<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The PHPUnit configuration of one run of the integration suite: the server's own, with its one suite
 * holding only the run's classes (docs/codingStandards.md, How tests are run).
 *
 * It is written in a folder below the server's, and PHPUnit reads a configuration's paths from the folder
 * the configuration is in, so every relative path the server's holds, the bootstrap's and those of the
 * code coverage reads, is led back to the server's folder.
 */
final readonly class RunConfiguration
{
    /** The attributes of the configuration's root element that hold a path. */
    private const array PATH_ATTRIBUTES = ['bootstrap', 'cacheDirectory', 'cacheResultFile'];

    /**
     * The run's configuration.
     *
     * @param  string  $server  The server's configuration, `phpunit.xml`.
     * @param  list<string>  $files  The run's test files, from the server's folder.
     * @param  string  $back  The way back from the configuration's folder to the server's, ending in `/`.
     * @param  string  $suite  The name of the run's one suite.
     *
     * @throws \InvalidArgumentException When the server's configuration cannot be read.
     */
    public static function write(string $server, array $files, string $back, string $suite = 'Feature'): string
    {
        $document = new \DOMDocument;
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;
        if (! @$document->loadXML($server, LIBXML_NONET) || $document->documentElement === null) {
            throw new \InvalidArgumentException('The server\'s PHPUnit configuration could not be read.');
        }
        $root = $document->documentElement;
        foreach (self::PATH_ATTRIBUTES as $attribute) {
            if ($root->hasAttribute($attribute)) {
                $root->setAttribute($attribute, self::led($root->getAttribute($attribute), $back));
            }
        }
        foreach (iterator_to_array($document->getElementsByTagName('source')) as $source) {
            foreach (['directory', 'file'] as $tag) {
                foreach (iterator_to_array($source->getElementsByTagName($tag)) as $path) {
                    $path->textContent = self::led(trim($path->textContent), $back);
                }
            }
        }
        $suites = $document->createElement('testsuites');
        $one = $document->createElement('testsuite');
        $one->setAttribute('name', $suite);
        $suites->appendChild($one);
        foreach ($files as $file) {
            $one->appendChild($document->createElement('file', htmlspecialchars(self::led($file, $back), ENT_XML1)));
        }
        $old = $document->getElementsByTagName('testsuites')->item(0);
        if ($old !== null) {
            $root->replaceChild($suites, $old);
        } else {
            $root->insertBefore($suites, $root->firstChild);
        }

        return (string) $document->saveXML();
    }

    /**
     * A path led back to the server's folder; one from the root stays as it is.
     *
     * @param  string  $path  The path, from the server's folder or from the root.
     * @param  string  $back  The way back, ending in `/`.
     */
    private static function led(string $path, string $back): string
    {
        return str_starts_with($path, '/') ? $path : $back.$path;
    }
}
