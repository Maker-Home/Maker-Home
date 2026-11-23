<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\DocumentEditor\ShowDocumentEditor;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/**
 * The page that proves the document editor (App\Http\Controllers\Admin\DocumentEditor): for a person
 * signed in, in development, a form with the labelled text area holding the sample text, the document's
 * files on it, and Save, with the committed editor's two files and the frontend's script and stylesheet
 * for it, all from the frontend, and nothing inline; Save drawing back what was sent, escaped; a browser
 * nobody is signed in through sent to sign in; neither route in production; and the committed files the
 * ones their README names.
 */
final class DocumentEditorScreenTest extends AdminScreenTestCase
{
    /** The editor's committed folder, under the public folder. */
    private const string VENDOR = 'assets/vendor/stacks-editor';

    public function test_the_page_draws_the_text_area_with_the_editors_files_from_the_frontend_and_nothing_inline(): void
    {
        $this->signInHolding([]);

        $page = $this->get('/admin/documentEditor');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/vendor/stacks-editor/styles\.css\?v=\d+">\s*<link rel="stylesheet" href="/assets/documentEditor\.css\?v=\d+">\s*<script src="/assets/vendor/stacks-editor/app\.bundle\.js\?v=\d+" defer></script>\s*<script src="/assets/documentEditor\.js\?v=\d+" defer></script>#', $html, 'The editor loads before the script that draws it, each from the frontend.');
        preg_match_all('/<(?:script|link)\b[^>]*\b(?:src|href)="([^"]*)"/i', $html, $loaded);
        foreach ($loaded[1] as $address) {
            $this->assertMatchesRegularExpression('#^/assets/#', $address, 'Every script and stylesheet is the frontend\'s own.');
        }
        $this->assertStringNotContainsString('stacks.min.css', $html, 'The editor\'s design system is not loaded.');
        $page->assertSee('<label class="form-label" id="documentEditorText-label" for="documentEditorText">Text</label>', false);
        $this->assertStringContainsString("data-testid=\"documentEditorText\">\n".e(ShowDocumentEditor::SAMPLE).'</textarea>', $html, 'The text area holds the sample, from the line after its tag.');
        $this->assertStringContainsString('data-mh-document-files="'.e(json_encode(ShowDocumentEditor::FILES, JSON_THROW_ON_ERROR)).'"', $html);
        $page->assertSee('<form method="post" action="/admin/documentEditor" data-mh-page data-testid="documentEditorForm">', false);
        $page->assertSee('<button type="submit" class="btn btn-primary" data-testid="documentEditorSave">Save</button>', false);
        $page->assertDontSee('data-testid="documentEditorPosted"', false);
    }

    public function test_save_draws_back_what_was_sent_escaped_with_its_line_ends_and_spaces(): void
    {
        $this->signInHolding([]);
        $sent = "First line  \nsecond <script>alert(1)</script> & **bold**";

        $page = $this->post('/admin/documentEditor', ['text' => $sent]);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString("data-testid=\"documentEditorPostedText\">\n".e($sent).'</pre>', $html);
        $this->assertStringContainsString("data-testid=\"documentEditorText\">\n".e($sent).'</textarea>', $html, 'The editor opens again on what was sent.');
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
    }

    public function test_a_browser_nobody_is_signed_in_through_is_sent_to_sign_in(): void
    {
        $this->get('/admin/documentEditor')->assertRedirectContains('/signIn?returnTo=');
    }

    public function test_neither_route_exists_in_production(): void
    {
        $previous = (string) getenv('MH_ENVIRONMENT');
        putenv('MH_ENVIRONMENT=production');
        $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = 'production';
        try {
            $app = $this->createApplication();
            $routes = $app->make(Router::class)->getRoutes();
            $page = $app->make(Kernel::class)->handle(Request::create('/admin/documentEditor'));
        } finally {
            putenv('MH_ENVIRONMENT='.$previous);
            $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = $previous;
        }

        $this->assertNotNull($this->app->make(Router::class)->getRoutes()->getByName('admin.documentEditor'), 'The route is there in development.');
        $this->assertNull($routes->getByName('admin.documentEditor'));
        $this->assertNull($routes->getByName('admin.documentEditor.save'));
        $this->assertNotSame(200, $page->getStatusCode());
    }

    public function test_the_committed_files_are_the_ones_their_readme_names_with_the_licence(): void
    {
        $folder = public_path(self::VENDOR);
        $files = array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
        sort($files);
        $readme = (string) file_get_contents($folder.'/README.md');

        $this->assertSame(['LICENSE', 'README.md', 'app.bundle.js', 'styles.css'], $files);
        $this->assertStringContainsString('The MIT License', (string) file_get_contents($folder.'/LICENSE'));
        $this->assertStringContainsString('| Version | 1.1.0 |', $readme);
        $this->assertStringContainsString('sha512-ZvXy6QzKVFMQ/i2knf2V9qNUacgkEbqRcWOvjlDSK1B2olfK2Sx00LELe009AeP2WM5TE+gSC3cMDKbosyvrMQ==', $readme);
        foreach (['app.bundle.js', 'styles.css'] as $file) {
            $stated = preg_match('/SHA-256 of `'.preg_quote($file, '/').'` \| `([0-9a-f]{64})`/', $readme, $found) === 1 ? $found[1] : null;
            $this->assertNotNull($stated, "The README states the SHA-256 of {$file}.");
            $this->assertSame($stated, hash_file('sha256', $folder.'/'.$file), $file);
        }
    }
}
