<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Blasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/blasts/{blastId}`: Delete a draft, from the box on its page that asks first
 * (docs/design.md MSG-4, removeBlast), and go back to the list. A blast with a message on record, a test
 * among them, is kept: the API's refusal is drawn beside Delete on the blast's page, in its words.
 */
final readonly class RemoveBlast
{
    /** The form's name on its page. */
    public const string FORM = 'remove';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The list and the blast's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Delete it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     * @param  string  $blastId  The blast's id, from the path.
     */
    public function __invoke(Request $request, string $blastId): RedirectResponse
    {
        $page = $this->urls->route('admin.blasts.show', ['blastId' => $blastId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removeBlast', self::FORM, $page);
        }
        $removed = $this->api->removeBlast($blastId, $etag);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeBlast', self::FORM, $page);
        }

        return $this->outcome->done($request, $this->urls->route('admin.blasts.index'), 'Deleted.');
    }
}
