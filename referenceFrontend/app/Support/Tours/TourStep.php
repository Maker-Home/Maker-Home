<?php

declare(strict_types=1);

namespace App\Support\Tours;

/**
 * One step of a guided tour (docs/design.md POR-21): the control it lights, by the name the control
 * gives itself in `data-mh-tour-target`, and the title and text of its popover. A step with no target
 * stands in the middle of the page. A step whose target is not on the page is left out where the tour
 * runs (public/assets/tour.js).
 *
 *     new TourStep('checkIn', 'Check in', 'Press Check in beside a name. Undo takes it back.')
 */
final readonly class TourStep
{
    /** What a target's name may be: a camelCase word, as an attribute's value is written. */
    public const string TARGET_PATTERN = '/^[a-z][A-Za-z0-9]*$/';

    /**
     * @param  ?string  $target  The name of the control it lights; null for a step in the middle of the page.
     * @param  string  $title  The popover's title, plain text.
     * @param  string  $text  The popover's text, plain text.
     *
     * @throws \LogicException When the target is not a camelCase word, or the title or the text is blank.
     */
    public function __construct(
        public ?string $target,
        public string $title,
        public string $text,
    ) {
        if ($target !== null && preg_match(self::TARGET_PATTERN, $target) !== 1) {
            throw new \LogicException("A tour's target is a camelCase word: {$target}.");
        }
        if (trim($title) === '' || trim($text) === '') {
            throw new \LogicException("A tour's step has a title and a text.");
        }
    }
}
