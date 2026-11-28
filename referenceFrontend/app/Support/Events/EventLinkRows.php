<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\ApiClient\EventLink;
use App\ApiClient\SetEventLinksRequestLinks;
use App\Support\Admin\FormInput;

/**
 * The rows of an event's links as a form draws and sends them (docs/design.md EVT-11): the instructor's
 * Links on the teaching card and the section Links of the admin's event page draw the same rows
 * (events.linkRow, inside the kit's repeater), each a title, a web address and a position, under one field
 * ({@see FIELD}), twenty at most ({@see MOST}). The list is sent whole (`setEventLinks`); nothing here is
 * kept.
 */
final class EventLinkRows
{
    /** The rows' field, as the operation names the list. */
    public const string FIELD = 'links';

    /** The most links an event lists, as the server takes them. */
    public const int MOST = 20;

    /**
     * The rows sent, as the list the server takes: each with a title or an address, in the order of their
     * positions, a row with no whole number for one after those with one, rows of the same position in the
     * order they were sent, each numbered again by its place.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the form sent them, by their places.
     * @return list<array{title: string, address: string, position: string}>
     */
    public static function ordered(array $sent): array
    {
        $rows = [];
        foreach (array_values($sent) as $at => $row) {
            $row = is_array($row) ? $row : [];
            $title = self::text($row, 'title');
            $address = self::text($row, 'address');
            if (trim($title) === '' && trim($address) === '') {
                continue;
            }
            $position = is_string($row['position'] ?? null) ? FormInput::wholeNumberOf(trim($row['position'])) : null;
            $rows[] = ['title' => $title, 'address' => $address, 'at' => $at, 'position' => $position ?? PHP_INT_MAX];
        }
        usort($rows, static fn (array $one, array $other): int => [$one['position'], $one['at']] <=> [$other['position'], $other['at']]);

        return array_map(static fn (array $row, int $place): array => ['title' => $row['title'], 'address' => $row['address'], 'position' => (string) ($place + 1)], $rows, array_keys($rows));
    }

    /**
     * The rows a form draws from the links an event lists, each numbered by its place in the list.
     *
     * @param  ?list<EventLink>  $links  The event's links as the server answered them; null where it gave none.
     * @return array<int, array{title: string, address: string, position: string}>
     */
    public static function ofLinks(?array $links): array
    {
        $rows = [];
        foreach ($links ?? [] as $place => $link) {
            $rows[$place] = ['title' => $link->title, 'address' => $link->address, 'position' => (string) ($place + 1)];
        }

        return $rows;
    }

    /**
     * The rows a form draws again from what it sent, by their places, each field as text.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the last sending of the form left them, by their places.
     * @return array<int, array{title: string, address: string, position: string}>
     */
    public static function ofSent(array $sent): array
    {
        $rows = [];
        foreach ($sent as $place => $row) {
            $row = is_array($row) ? $row : [];
            $rows[(int) $place] = ['title' => self::text($row, 'title'), 'address' => self::text($row, 'address'), 'position' => self::text($row, 'position')];
        }

        return $rows;
    }

    /**
     * The list as the operation takes it.
     *
     * @param  list<array{title: string, address: string, position: string}>  $rows  The rows, ordered ({@see ordered()}).
     * @return list<SetEventLinksRequestLinks>
     */
    public static function toLinks(array $rows): array
    {
        return array_map(static fn (array $row): SetEventLinksRequestLinks => new SetEventLinksRequestLinks($row['title'], $row['address']), $rows);
    }

    /**
     * What a list is, as one line a form carries beside its rows, so that one sent as it was drawn is told
     * apart from one changed: each link's title and address, in order.
     *
     * @param  array<array-key, array{title: string, address: string}>  $links  The links, in order.
     */
    public static function signature(array $links): string
    {
        return hash('sha256', json_encode(array_map(static fn (array $link): array => [$link['title'], $link['address']], array_values($links)), JSON_THROW_ON_ERROR));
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
