<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/violations/{violationId}/files/new`: the form that adds a file to a violation (docs/design.md
 * VIO-2, addViolationFile), which Add file in the head of the violation's card Files opens in a modal where the
 * browser runs no script, and which is a page of its own. It reads nothing: the field and the idempotency key
 * its press sends once are all it draws, and the API refuses an eleventh file, or one that is no picture or
 * PDF, in its own words.
 */
final readonly class ShowAddViolationFile
{
    /** The form's title. */
    public const string TITLE = 'Add a file';

    /**
     * @param  IdempotencyKeys  $keys  The key the form sends, kept across a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list the violation's page was opened from and what the last sending of the form left.
     * @param  string  $violationId  The violation's id, from the path.
     */
    public function __invoke(Request $request, string $violationId): Response
    {
        return new Response($this->views->make('admin.violations.addFile', [
            'violationId' => $violationId,
            'fromList' => OpenedFrom::keptOrSent($request),
            'fileKey' => $this->keys->forForm($request, ShowViolation::FILE_FORM),
        ])->render());
    }
}
