<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Admin\AdminFeedback;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The page's notice: what a write flashed for what it did, and its refusal that names no form, are drawn by the page
 * shell once, before the page's head, on every layout (<x-notices>), and in the box of a form's own page instead where
 * the page is one, while a refusal of a form stays the form's (`docs/reference/frontend.md`, How a write is answered).
 *
 * Each page here is drawn by a route of the test's own, in a layout that asks the API nothing.
 */
final class ShellNoticesTest extends TestCase
{
    /** What a write flashed for what it did. */
    private const string DONE = 'The picture was added.';

    /** The words of a refusal. */
    private const string REFUSED = 'The class is full. Choose another day.';

    /** The page of each layout, as a view's source, each with its head. */
    private const array LAYOUTS = [
        'page' => '<x-layouts.page title="Sample" site-name="Sample organization"><x-page-header title="Sample page" /></x-layouts.page>',
        'public' => '<x-layouts.public title="Sample" site-name="Sample organization"><x-page-header title="Sample page" /></x-layouts.public>',
        'badge' => '<x-layouts.badge title="Sample" close="/" home="/" site-name="Sample organization"><x-page-header title="Sample page" /></x-layouts.badge>',
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::LAYOUTS as $layout => $source) {
            Route::middleware('web')->get('/noticeIn/'.$layout, static fn (): string => Blade::render($source));
        }
        Route::middleware('web')->get('/noticeBeside', static fn (): string => Blade::render(
            '<x-layouts.page title="Sample" site-name="Sample organization"><x-page-header title="Sample page" /><x-refusal :refusal="\App\Services\Admin\AdminFeedback::refusalFrom(session(\App\Services\Admin\AdminFeedback::REFUSAL))" /></x-layouts.page>',
        ));
        Route::middleware('web')->get('/noticeInBox', static fn (): string => Blade::render(
            '<x-layouts.page title="Sample" site-name="Sample organization"><x-modal-page title="Add a picture" back="/" action="/send" save="Add picture"><p>Fields</p></x-modal-page></x-layouts.page>',
        ));
    }

    public function test_the_shell_draws_the_done_line_once_before_the_pages_head_on_every_layout(): void
    {
        $this->assertStringNotContainsString('data-testid="done"', self::page($this->get('/noticeIn/page')), 'Nothing flashed, nothing drawn.');
        foreach (array_keys(self::LAYOUTS) as $layout) {
            $html = $this->flashedThen('/noticeIn/'.$layout, [AdminFeedback::DONE => self::DONE]);

            $this->assertSame(1, substr_count($html, 'data-testid="done"'), "The {$layout} layout draws the done line once.");
            $this->assertStringContainsString('<div class="alert alert-success" role="status" data-mh-notice data-testid="done">'.self::DONE.'</div>', $html, "The {$layout} layout draws it as a status.");
            $this->assertLessThan(strpos($html, '<h1'), strpos($html, self::DONE), "With script off, on the {$layout} layout, the line stands before the page's h1.");
        }
    }

    public function test_a_refusal_that_names_no_form_is_an_alert_that_stays_and_one_of_a_form_is_left_to_its_form(): void
    {
        $html = $this->flashedThen('/noticeIn/public', [AdminFeedback::REFUSAL => ['code' => 'conflict', 'message' => self::REFUSED, 'fields' => []]]);
        $this->assertMatchesRegularExpression('#<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="conflict" data-mh-notice >#', $html, 'The page\'s refusal is an alert, marked a notice.');
        $this->assertLessThan(strpos($html, '<h1'), strpos($html, self::REFUSED));

        $ofAForm = $this->flashedThen('/noticeIn/public', [AdminFeedback::REFUSAL => ['form' => 'picture', 'code' => 'conflict', 'message' => self::REFUSED, 'fields' => ['file' => 'Choose a picture.']]]);
        $this->assertStringNotContainsString(self::REFUSED, $ofAForm, 'A refusal of a form is not the shell\'s.');
    }

    public function test_a_refusal_the_page_draws_beside_its_control_is_not_said_again_and_keeps_its_place(): void
    {
        $html = $this->flashedThen('/noticeBeside', [AdminFeedback::REFUSAL => ['code' => 'conflict', 'message' => self::REFUSED, 'fields' => ['file' => 'Choose a picture.']]]);

        $this->assertSame(1, substr_count($html, self::REFUSED), 'Drawn once, where the page put it.');
        $this->assertGreaterThan(strpos($html, '<h1'), strpos($html, self::REFUSED), 'It stays after the head, where the page drew it.');
        $this->assertStringContainsString('<li>Choose a picture.</li>', $html, 'Its field\'s words are drawn with it.');
        $this->assertDoesNotMatchRegularExpression('#data-mh-notice(?!s)#', $html, 'It is not made a notice.');
    }

    public function test_a_forms_own_page_draws_the_notice_in_its_box_and_the_shell_draws_none(): void
    {
        $html = $this->flashedThen('/noticeInBox', [AdminFeedback::DONE => self::DONE]);

        $this->assertSame(1, substr_count($html, 'data-testid="done"'));
        $this->assertMatchesRegularExpression('#data-mh-modal-body[^>]*>\s*<div class="alert alert-success" role="status" data-mh-notice data-testid="done">#', $html, 'The box holds it, first, so the modal shows it.');
    }

    /**
     * Flash for the next request, as a write's answer does, and read a page.
     *
     * @param  string  $path  The page.
     * @param  array<string, mixed>  $flashed  What the write flashed, by key.
     */
    private function flashedThen(string $path, array $flashed): string
    {
        $response = $this->withSession([...$flashed, '_flash' => ['old' => [], 'new' => array_keys($flashed)]])->get($path);

        return self::page($response);
    }

    /**
     * A page's markup, once it is answered.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private static function page(TestResponse $response): string
    {
        return (string) $response->assertOk()->getContent();
    }
}
