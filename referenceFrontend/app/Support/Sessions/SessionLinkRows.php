<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\ApiClient\ProgramLink;
use App\ApiClient\SessionLink;
use App\ApiClient\SetSessionLinksRequestLinks;
use App\Support\Admin\FormInput;

/**
 * The rows of a session's links as a form draws and sends them (docs/design.md EVT-11): the instructor's
 * Links on the teaching card and the section Links of the admin's session page draw the same rows
 * (events.linkRow, inside the kit's repeater), each a title, a description, a web address and a position, under one field
 * ({@see FIELD}). The list is sent whole (`setSessionLinks`); nothing here is
 * kept. The card Links of the admin's program page draws a program's links with the same rows, with no limit
 * on their count (`setProgramLinks`).
 */
final class SessionLinkRows
{
    /** The rows' field, as the operation names the list. */
    public const string FIELD = 'links';

    /**
     * The rows sent, as the list the server takes: each with a title, a description or an address, in the order of their
     * positions, a row with no whole number for one after those with one, rows of the same position in the
     * order they were sent, each numbered again by its place.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the form sent them, by their places.
     * @return list<array{title: string, description: string, url: string, position: string}>
     */
    public static function ordered(array $sent): array
    {
        $rows = [];
        foreach (array_values($sent) as $at => $row) {
            $row = is_array($row) ? $row : [];
            $title = self::text($row, 'title');
            $description = self::text($row, 'description');
            $url = self::text($row, 'url');
            if (trim($title) === '' && trim($description) === '' && trim($url) === '') {
                continue;
            }
            $position = is_string($row['position'] ?? null) ? FormInput::wholeNumberOf(trim($row['position'])) : null;
            $rows[] = ['title' => $title, 'description' => $description, 'url' => $url, 'at' => $at, 'position' => $position ?? PHP_INT_MAX];
        }
        usort($rows, static fn (array $one, array $other): int => [$one['position'], $one['at']] <=> [$other['position'], $other['at']]);

        return array_map(static fn (array $row, int $place): array => ['title' => $row['title'], 'description' => $row['description'], 'url' => $row['url'], 'position' => (string) ($place + 1)], $rows, array_keys($rows));
    }

    /**
     * The rows a form draws from the links a session or a program lists, each numbered by its place in the list.
     *
     * @param  ?list<SessionLink|ProgramLink>  $links  The links as the server answered them; null where it gave none.
     * @return array<int, array{title: string, description: string, url: string, position: string}>
     */
    public static function ofLinks(?array $links): array
    {
        $rows = [];
        foreach ($links ?? [] as $place => $link) {
            $rows[$place] = ['title' => $link->title, 'description' => $link->description, 'url' => $link->url, 'position' => (string) ($place + 1)];
        }

        return $rows;
    }

    /**
     * The rows a form draws again from what it sent, by their places, each field as text.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the last sending of the form left them, by their places.
     * @return array<int, array{title: string, description: string, url: string, position: string}>
     */
    public static function ofSent(array $sent): array
    {
        $rows = [];
        foreach ($sent as $place => $row) {
            $row = is_array($row) ? $row : [];
            $rows[(int) $place] = ['title' => self::text($row, 'title'), 'description' => self::text($row, 'description'), 'url' => self::text($row, 'url'), 'position' => self::text($row, 'position')];
        }

        return $rows;
    }

    /**
     * The list as the operation takes it.
     *
     * @param  list<array{title: string, description: string, url: string, position: string}>  $rows  The rows, ordered ({@see ordered()}).
     * @return list<SetSessionLinksRequestLinks>
     */
    public static function toLinks(array $rows): array
    {
        return array_map(static fn (array $row): SetSessionLinksRequestLinks => new SetSessionLinksRequestLinks(title: $row['title'], description: $row['description'], url: $row['url']), $rows);
    }

    /**
     * What a list is, as one line a form carries beside its rows, so that one sent as it was drawn is told
     * apart from one changed: each link's title, description and address, in order.
     *
     * @param  array<array-key, array{title: string, description: string, url: string}>  $links  The links, in order.
     */
    public static function signature(array $links): string
    {
        return hash('sha256', json_encode(array_map(static fn (array $link): array => [$link['title'], $link['description'], $link['url']], array_values($links)), JSON_THROW_ON_ERROR));
    }

    /**
     * One field of a row sent, as text, or empty where it was not sent as text.
     *
     * @param  array<array-key, mixed>  $row  The row's fields as sent.
     * @param  string  $field  The field.
     */
    private static function text(array $row, string $field): string
    {
        return is_string($row[$field] ?? null) ? $row[$field] : '';
    }
}
