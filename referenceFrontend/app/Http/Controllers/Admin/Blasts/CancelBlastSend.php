<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Blasts;

use App\ApiClient\ApiClient;
use App\ApiClient\BlastStatus;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/blasts/{blastId}/send`: Cancel send, from the box on a blast's page that asks first
 * (docs/design.md MSG-4, MSG-5, cancelBlastSend). Before the send starts the blast is a draft again; once
 * it started, those not yet sent to are not sent to, and it reads canceled. Either way the browser goes
 * back to the page, which redraws its status, its actions and its results in place; a refusal stands
 * beside the press, in the API's words.
 */
final readonly class CancelBlastSend
{
    /** The form's name on its page. */
    public const string FORM = 'cancelSend';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The blast's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     * @param  string  $blastId  The blast's id, from the path.
     */
    public function __invoke(Request $request, string $blastId): RedirectResponse
    {
        $page = $this->urls->route('admin.blasts.show', ['blastId' => $blastId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelBlastSend', self::FORM, $page);
        }
        $canceled = $this->api->cancelBlastSend($blastId, $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelBlastSend', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, $canceled->status === BlastStatus::Draft
            ? 'The send was canceled. The blast is a draft again.'
            : 'The send was stopped.');
    }
}
