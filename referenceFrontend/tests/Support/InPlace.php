<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Http\Middleware\RespondToModal;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use PHPUnit\Framework\Assert;

/**
 * A press as public/assets/parts.js sends it, and the page as it reads it, for the tests of the screens
 * whose presses act in place: the headers a press carries, the headers a form of the modal carries, and
 * one part of a page, whole, held to being a part.
 */
final class InPlace
{
    /**
     * The server's values of a press sent in place from a page: the header that names the parts its
     * answer redraws, and the page it was pressed on, as the browser's Referer gives it.
     *
     * @param  string  $target  The parts it names.
     * @param  string  $from  The page it was pressed on.
     * @return array<string, string>
     */
    public static function pressed(string $target, string $from): array
    {
        return [self::server(RespondToModal::TARGET_HEADER) => $target, 'HTTP_REFERER' => $from, 'HTTP_ACCEPT' => 'text/html'];
    }

    /**
     * The server's values of a form sent from the modal over a page (public/assets/modal.js), whose
     * Referer is the page under the modal.
     *
     * @param  string  $under  The page under the modal.
     * @return array<string, string>
     */
    public static function fromModal(string $under): array
    {
        return [self::server(RespondToModal::HEADER) => '1', 'HTTP_REFERER' => $under, 'HTTP_ACCEPT' => 'text/html'];
    }

    /**
     * The headers of the page the script reads once a press is answered, which names the parts it takes.
     *
     * @param  string  $target  The parts it takes.
     * @return array<string, string>
     */
    public static function read(string $target): array
    {
        return [RespondToModal::TARGET_HEADER => $target, 'Accept' => 'text/html'];
    }

    /**
     * The element of a page with an id, whole, held to being a part (an id and data-mh-part).
     *
     * @param  string  $html  The page.
     * @param  string  $id  The id.
     */
    public static function part(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->getElementById($id);
        Assert::assertNotNull($element, 'The page draws '.$id.'.');
        Assert::assertTrue($element->hasAttribute('data-mh-part'), $id.' is a part.');

        return $document->saveHtml($element);
    }

    /**
     * Each part a target names, whole, by its id, each held to being a part of the page.
     *
     * @param  string  $html  The page.
     * @param  string  $target  The parts, as a press names them.
     * @return array<string, string>
     */
    public static function parts(string $html, string $target): array
    {
        $parts = [];
        foreach (preg_split('/\s+/', trim($target), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
            $parts[$id] = self::part($html, $id);
        }

        return $parts;
    }

    /**
     * Assert that a part, as a press redraws it, draws a control the person lacks the permission for
     * disabled: a button that cannot be pressed and says why.
     *
     * @param  string  $part  The part, whole.
     * @param  string  $testid  The control's data-testid.
     * @param  string  $words  What it says: the kit's sentence, or the page's own.
     */
    public static function assertDisabledIn(string $part, string $testid, string $words = NoPermission::WORDS): void
    {
        $controls = HTMLDocument::createFromString('<!doctype html><body>'.$part, LIBXML_NOERROR)->querySelectorAll('[data-testid="'.$testid.'"]');
        Assert::assertGreaterThan(0, count($controls), 'The part draws '.$testid.'.');
        foreach ($controls as $control) {
            Assert::assertSame('BUTTON', $control->tagName, $testid.' is drawn as a disabled button.');
            Assert::assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
            Assert::assertSame($words, $control->getAttribute('title'), $testid.' says the person does not have permission for it.');
        }
    }

    /**
     * The name a header has among the server's values.
     *
     * @param  string  $header  The header.
     */
    private static function server(string $header): string
    {
        return 'HTTP_'.strtoupper(str_replace('-', '_', $header));
    }
}
