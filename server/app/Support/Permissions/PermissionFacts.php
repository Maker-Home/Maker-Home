<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Services\Contract\PermissionCatalogue;

/**
 * The facts about the permissions that no operation's route can state (docs/design.md PRM-1, PRM-5, API-10),
 * written by hand and kept small: the marks of a key, its meaning and words where the default would mislead,
 * the group of a resource no route names, and the grid a screen draws, its second rows, extra ticks, minor
 * verbs and sentences. The generator of the permissions' catalogue reads them beside what the routes declare
 * ({@see PermissionCatalogue}), and fails a fact for a key no operation declares.
 *
 * A key is named by its string, never by a case of the catalogue, since these are read before the case
 * exists. Each constant is the default of the property beside it, so a test gives facts of its own.
 */
final readonly class PermissionFacts
{
    /**
     * The marks of a key, where it has one: the types of record a holding of it may be limited to (PRM-5), and
     * whether it reads a person's personal data.
     *
     * @var array<string, array{mayBeLimitedTo: list<string>, readsPersonalData: bool}>
     */
    public const array MARKS = [];

    /**
     * What a key means, in one sentence, by the key: the catalogue's `meaning`.
     *
     * @var array<string, string>
     */
    public const array MEANINGS = [];

    /**
     * The words a screen shows for a key, where the default (the action's word and the resource's noun in the
     * plural) would mislead: every named verb, and a standard action known by another word.
     *
     * @var array<string, string>
     */
    public const array WORDS = [];

    /**
     * A resource's noun in the plural, by the resource, where its name split into words would not read.
     *
     * @var array<string, string>
     */
    public const array NOUNS = [];

    /**
     * The group, an API tag, of a resource no route's path names by the rule, by the resource as
     * `area.resource`.
     *
     * @var array<string, string>
     */
    public const array GROUPS = [];

    /**
     * The second row of a group, by its tag: its title, the resources (`area.resource`) whose standard
     * permissions are drawn on it, and the verbs' permissions drawn on it, by key.
     *
     * @var array<string, array{title: string, resources: list<string>, permissions: list<string>}>
     */
    public const array SECOND_ROWS = [];

    /**
     * The extra ticks, in the order a screen draws them: the tag of the row each is on, its label, the keys it
     * gives and its sentence. A tick on a second row names that row's tag, and its permissions are of that row.
     *
     * @var list<array{tag: string, label: string, permissions: list<string>, sentence: string}>
     */
    public const array TICKS = [];

    /**
     * The minor verbs, by key: the column of its row each is drawn in, and why it is minor.
     *
     * @var array<string, array{column: string, reason: string}>
     */
    public const array MINOR_VERBS = [];

    /**
     * The column a standard permission is drawn in, by key, where it is not its action's.
     *
     * @var array<string, string>
     */
    public const array COLUMNS = [];

    /**
     * The sentence of a cell, by `<row name>.<column>`.
     *
     * @var array<string, string>
     */
    public const array CELL_SENTENCES = [];

    /**
     * The sentence under an opened row of a single permission, by key.
     *
     * @var array<string, string>
     */
    public const array PERMISSION_SENTENCES = [];

    /**
     * @param  array<string, array{mayBeLimitedTo: list<string>, readsPersonalData: bool}>  $marks  {@see self::MARKS}
     * @param  array<string, string>  $meanings  {@see self::MEANINGS}
     * @param  array<string, string>  $words  {@see self::WORDS}
     * @param  array<string, string>  $nouns  {@see self::NOUNS}
     * @param  array<string, string>  $groups  {@see self::GROUPS}
     * @param  array<string, array{title: string, resources: list<string>, permissions: list<string>}>  $secondRows  {@see self::SECOND_ROWS}
     * @param  list<array{tag: string, label: string, permissions: list<string>, sentence: string}>  $ticks  {@see self::TICKS}
     * @param  array<string, array{column: string, reason: string}>  $minorVerbs  {@see self::MINOR_VERBS}
     * @param  array<string, string>  $columns  {@see self::COLUMNS}
     * @param  array<string, string>  $cellSentences  {@see self::CELL_SENTENCES}
     * @param  array<string, string>  $permissionSentences  {@see self::PERMISSION_SENTENCES}
     */
    public function __construct(
        public array $marks = self::MARKS,
        public array $meanings = self::MEANINGS,
        public array $words = self::WORDS,
        public array $nouns = self::NOUNS,
        public array $groups = self::GROUPS,
        public array $secondRows = self::SECOND_ROWS,
        public array $ticks = self::TICKS,
        public array $minorVerbs = self::MINOR_VERBS,
        public array $columns = self::COLUMNS,
        public array $cellSentences = self::CELL_SENTENCES,
        public array $permissionSentences = self::PERMISSION_SENTENCES,
    ) {}
}
