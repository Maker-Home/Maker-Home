<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/people/{personId}/photo`: remove a person's photo (docs/design.md MEM-13,
 * removePersonPhoto), from the "are you sure" in the Details card of the person's page; with it goes its
 * place in the directory and on the page of a class they teach. Back to the person's page, which says
 * so, or shows the API's refusal in the Details card. Where they gave no photo, their picture being their
 * Gravatar, the card says there is no uploaded photo to remove ({@see NO_UPLOAD}). It goes with the person's version tag the box was
 * drawn with ({@see RecordTags}).
 */
final readonly class RemovePersonPhoto
{
    /** What the card says where the person gave no photo to remove. */
    public const string NO_UPLOAD = 'There is no uploaded photo to remove.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The person's page.
     * @param  AdminFeedback  $feedback  The card's sentence where there was no uploaded photo.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the tag it was drawn with.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $page = $this->urls->route('admin.people.show', ['personId' => $personId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removePersonPhoto', SetPersonPhoto::FORM, $page);
        }
        $removed = $this->api->removePersonPhoto($personId, $etag);
        if ($removed instanceof Refusal && $removed->error->code === RefusalCode::NotFound->value) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::NotFound->value, self::NO_UPLOAD), SetPersonPhoto::FORM);

            return new RedirectResponse($page, 303);
        }
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removePersonPhoto', SetPersonPhoto::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'The photo was removed.');
    }
}
