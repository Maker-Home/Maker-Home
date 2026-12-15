<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/programs/{programId}`: retire a program (docs/design.md EVT-1, retireProgram), from behind
 * the box on its page that asks first. It leaves the list and is offered to no new class; the classes
 * made from it keep its name and what they took from it. A program retired already is answered as it is. It
 * goes with the program's version tag the box was drawn with ({@see RecordTags}), and comes back to the page
 * with the list it was opened from, so its stepping stays.
 */
final readonly class RetireProgram
{
    /** The form's name on the program's page. */
    public const string FORM = 'retire';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The program's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $programId  The program's id, from the path.
     */
    public function __invoke(Request $request, string $programId): RedirectResponse
    {
        $page = $this->urls->route('admin.programs.show', ['programId' => $programId, ...ChangeProgram::listOf($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireProgram', self::FORM, $page);
        }
        $retired = $this->api->retireProgram($programId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireProgram', self::FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowProgram::WHOLE);
    }
}
