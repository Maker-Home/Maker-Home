<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/{certificationId}/holders/new`, and the same by POST: Grant, from a certification's page
 * (docs/design.md CERT-4): the certification (readCertification), and a search of the roll by the words of
 * a name or an email address (listPeople), ten at a time by its own cursor, only once enough is typed
 * and only where the caller may search the roll. Each person found leads to the form on their own page
 * that grants it, with this certification chosen. A caller who may not search the roll is drawn the box and
 * Search disabled, and told to grant it from the person's page. Its box is the kit's combobox, which asks
 * this page by POST as a person types and reads its rows; with script off it is a GET form, and each search
 * is a page of its own.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindCertificationHolder
{
    /** The page's title. */
    public const string TITLE = 'Grant';

    /** The query's name of the search's cursor. */
    public const string CURSOR = 'cursor';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page for a refusal of the certification.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query, or the words in its body for a POST.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response
    {
        $this->access->token();
        $certification = $this->pool->readCertification($certificationId)->answer();
        if ($certification instanceof Refusal) {
            return $this->pages->refusedPage($certification, 'readCertification', self::TITLE);
        }
        $words = TypedWords::sent($request);
        $found = $words->askable() && $this->access->mayCall('listPeople') ? $this->pool->listPeople($words->text, cursor: FormInput::query($request, self::CURSOR), limit: Combobox::ROWS, returnTotalSize: true)->answer() : null;
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;

        return new Response($this->views->make('admin.certifications.find', [
            'certification' => $certification,
            'maySearch' => $this->access->mayCall('listPeople'),
            'words' => $words->text,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
