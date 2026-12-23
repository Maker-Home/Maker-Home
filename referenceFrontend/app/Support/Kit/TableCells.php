<?php

declare(strict_types=1);

namespace App\Support\Kit;

use Dom\HTMLDocument;

/**
 * What `<x-table>` does to the rows a page gives it, so that on a phone each row reads as a block of
 * "heading: value" lines: every cell is given its column's heading, as `data-label`, which the stylesheet
 * writes before the value.
 *
 * A cell that already says its heading keeps it. A cell of the actions column is marked `data-actions`, so
 * the stylesheet sets its buttons apart and writes no heading before them. The rows are the page's own
 * markup, which Blade has already escaped; they are read with PHP's HTML5 parser and written out again by
 * it, so nothing is pasted together from text.
 */
final readonly class TableCells
{
    /** The actions column's heading where the page gives it none, which a screen reader alone reads: no table header is empty. */
    public const string ACTIONS = 'Actions';

    /**
     * The rows, with each cell given its column's heading.
     *
     * @param  string  $rows  The rows' markup: `<tr>` elements, as the table's body holds them.
     * @param  list<string>  $headings  The columns' headings, in order.
     * @param  bool  $actions  Whether the last column holds the row's actions.
     */
    public static function labelled(string $rows, array $headings, bool $actions = false): string
    {
        if (trim($rows) === '') {
            return '';
        }
        $document = HTMLDocument::createFromString('<!doctype html><table><tbody>'.$rows.'</tbody></table>', LIBXML_NOERROR);
        $body = $document->querySelector('tbody');
        if ($body === null) {
            return $rows;
        }
        $last = count($headings) - 1;
        foreach ($body->children as $row) {
            if ($row->localName !== 'tr') {
                continue;
            }
            $column = 0;
            foreach ($row->children as $cell) {
                if ($cell->localName !== 'td' && $cell->localName !== 'th') {
                    continue;
                }
                if ($actions && $column === $last) {
                    $cell->setAttribute('data-actions', '');
                } elseif (isset($headings[$column]) && ! $cell->hasAttribute('data-label')) {
                    $cell->setAttribute('data-label', $headings[$column]);
                }
                $column += max(1, (int) $cell->getAttribute('colspan'));
            }
        }

        $written = '';
        foreach ($body->childNodes as $node) {
            $written .= $document->saveHtml($node);
        }

        return $written;
    }
}
