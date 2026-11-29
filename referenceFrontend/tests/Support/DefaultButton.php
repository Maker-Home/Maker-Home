<?php

declare(strict_types=1);

namespace Tests\Support;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * The button a browser presses when Enter is pressed in a field of a form: the form's default button, the
 * first submit button in the page's order whose form is that form, by its form attribute or by standing
 * inside it, seen or not and enabled or not (HTML, "Implicit submission"). A browser sends nothing where it
 * is disabled.
 */
final class DefaultButton
{
    /**
     * The default button of the form of this id on a page; null where the form has no submit button.
     *
     * @param  string  $html  The page, or the part of it that holds the form and its buttons.
     * @param  string  $formId  The form's id.
     */
    public static function of(string $html, string $formId): ?Element
    {
        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach ($page->querySelectorAll('button, input') as $control) {
            $type = strtolower((string) $control->getAttribute('type'));
            $submits = $control->tagName === 'BUTTON' ? ! in_array($type, ['button', 'reset'], true) : in_array($type, ['submit', 'image'], true);
            if (! $submits) {
                continue;
            }
            $owner = $control->hasAttribute('form') ? $control->getAttribute('form') : $control->closest('form')?->getAttribute('id');
            if ($owner === $formId) {
                return $control;
            }
        }

        return null;
    }
}
