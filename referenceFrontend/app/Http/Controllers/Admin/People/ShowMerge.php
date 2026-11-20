<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/merges/{mergedPersonId}`: the two records side by side before one is
 * merged into the other (docs/design.md MEM-14), the exact change shown before it is made. The record in
 * the path's first place is kept and the second is merged into it; both histories are kept. Where
 * either has a sign-in, the person chooses on this page whose sign-in is kept, and the merge then
 * belongs to mergePeopleWithSignIn, which asks a reauthentication each time. The form carries the kept
 * record's version tag as this page read it ({@see RecordTags}).
 */
final readonly class ShowMerge
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The record kept, from the path.
     * @param  string  $mergedPersonId  The record merged into it, from the path.
     */
    public function __invoke(Request $request, string $personId, string $mergedPersonId): Response
    {
        $kept = $this->api->readPerson($personId);
        if ($kept instanceof Refusal) {
            return $this->pages->refusedPage($kept, 'readPerson', 'Merge');
        }
        $merged = $this->api->readPerson($mergedPersonId);
        if ($merged instanceof Refusal) {
            return $this->pages->refusedPage($merged, 'readPerson', 'Merge');
        }

        return new Response($this->views->make('admin.people.merge', ['kept' => $kept, 'merged' => $merged, 'etag' => RecordTags::forForm($request, MergePeople::FORM, $kept->etag)])->render());
    }
}
