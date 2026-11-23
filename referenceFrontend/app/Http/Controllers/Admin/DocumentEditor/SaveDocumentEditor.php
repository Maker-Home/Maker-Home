<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DocumentEditor;

use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `POST /admin/documentEditor`: the editor's page sent. It answers with the page again, its text area
 * holding the text that was sent and, under the form, that text drawn back as it was received, escaped,
 * so the Markdown the editor wrote can be read. It calls no operation and keeps nothing. It is served
 * where {@see ShowDocumentEditor} is, and nowhere else.
 */
final readonly class SaveDocumentEditor
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page, with what was sent.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): View
    {
        $text = FormInput::text($request, 'text');

        return $this->views->make('admin.documentEditor.show', ['text' => $text, 'posted' => $text, 'files' => ShowDocumentEditor::FILES]);
    }
}
