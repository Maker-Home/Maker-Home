<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DocumentEditor;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /admin/documentEditor`: the page that proves the committed rich text and Markdown editor
 * (public/assets/vendor/stacks-editor/) under the content security policy, before the page that edits a
 * document's text is built with it. A form with one text area holding a sample text, which
 * public/assets/documentEditor.js draws the editor in place of, and Save, which sends it to
 * {@see SaveDocumentEditor}. It calls no operation and keeps nothing. It is served in the local and
 * testing environments alone (routes/web/adminDocumentEditor.php), and is deleted when the editing page
 * lands.
 */
final readonly class ShowDocumentEditor
{
    /** The page's title. */
    public const string TITLE = 'Document editor';

    /** The text the text area holds when the page opens: some of each part of Markdown a document holds. */
    public const string SAMPLE = "# Using the laser cutter\n\n"
        ."Read this before your **first cut**. Ask an *instructor* when anything is unclear.\n\n"
        ."## Before you start\n\n"
        ."1. Check the bed is clear.\n"
        ."2. Turn on the air assist.\n"
        ."3. Focus the lens.\n\n"
        ."- Never leave a cut running.\n"
        ."- Keep the lid closed.\n\n"
        ."> A fire can start in seconds.\n\n"
        ."---\n\n"
        ."The full manual is at https://example.org/manual, and the [shop rules](file:sampleShopRules) are attached.\n\n"
        ."![Floor plan](file:sampleFloorPlan)\n";

    /**
     * The files a sample document holds, which the editor may link to or show: each its id, its name,
     * whether it is a picture, and for a picture the frontend's address it is drawn from.
     *
     * @var list<array{id: string, name: string, picture: bool, address: ?string}>
     */
    public const array FILES = [
        ['id' => 'sampleFloorPlan', 'name' => 'Floor plan', 'picture' => true, 'address' => '/assets/portal/icon.svg'],
        ['id' => 'sampleShopRules', 'name' => 'Shop rules', 'picture' => false, 'address' => null],
    ];

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page, with the sample text.
     */
    public function __invoke(): View
    {
        return $this->views->make('admin.documentEditor.show', ['text' => self::SAMPLE, 'posted' => null, 'files' => self::FILES]);
    }
}
