<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\DocumentNodeType;
use App\Support\Portal\DocumentNode;

/**
 * The shared file of Markdown cases, `tests/Fixtures/markdown.json`, which the frontend's reader and the
 * document editor's browser spec both read (docs/design.md CNT-7, SEC-19): each case a Markdown text, what
 * the editor gives back of it, and the reader's tree of it, in the file's own shape ({@see self::tree()}).
 */
final class MarkdownCases
{
    /**
     * The file's cases, each by its name.
     *
     * @return array<string, array{name: string, group: string, subset: string, markdown: string, roundTrip: ?string, tree: list<mixed>}>
     */
    public static function all(): array
    {
        $cases = [];
        foreach (self::file()['cases'] as $case) {
            $cases[$case['name']] = $case;
        }

        return $cases;
    }

    /**
     * The ids of the document's own files, which the cases' pictures and file links may name.
     *
     * @return list<string>
     */
    public static function files(): array
    {
        return self::file()['files'];
    }

    /**
     * Nodes in the file's shape: text as its string, and every other node an object of its type, what that
     * type needs, and its children.
     *
     * @param  list<DocumentNode>  $nodes  The reader's nodes.
     * @return list<mixed>
     */
    public static function tree(array $nodes): array
    {
        return array_map(static function (DocumentNode $node): string|array {
            if ($node->type === DocumentNodeType::Text) {
                return $node->text;
            }
            $shape = ['type' => $node->type->value];
            if ($node->type === DocumentNodeType::Heading) {
                $shape['level'] = $node->level;
            }
            if ($node->type === DocumentNodeType::NumberedList) {
                $shape['start'] = $node->start;
            }
            if (in_array($node->type, [DocumentNodeType::BulletList, DocumentNodeType::NumberedList], true)) {
                $shape['tight'] = $node->tight;
            }
            if ($node->address !== null) {
                $shape['address'] = $node->address;
            }
            if ($node->fileId !== null) {
                $shape['fileId'] = $node->fileId;
            }
            if ($node->type === DocumentNodeType::Picture) {
                $shape['text'] = $node->text;
            }
            if ($node->title !== null) {
                $shape['title'] = $node->title;
            }
            if ($node->children !== []) {
                $shape['children'] = self::tree($node->children);
            }

            return $shape;
        }, $nodes);
    }

    /**
     * The file, read.
     *
     * @return array{files: list<string>, cases: list<array{name: string, group: string, subset: string, markdown: string, roundTrip: ?string, tree: list<mixed>}>}
     */
    private static function file(): array
    {
        /** @var array{files: list<string>, cases: list<array{name: string, group: string, subset: string, markdown: string, roundTrip: ?string, tree: list<mixed>}>} $file */
        $file = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/markdown.json'), true, 1024, JSON_THROW_ON_ERROR);

        return $file;
    }
}
