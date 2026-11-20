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
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/people/{personId}/privatePhoto`: keep the picture chosen or taken as the person's
 * private photo, in place of the one they had (docs/design.md MEM-13, MEM-18,
 * setPersonPrivatePhoto). Its bytes go to the API as they came, which reads their type from them and
 * refuses a file that is no picture it takes, or too large, in its own words; the frontend keeps nothing
 * of it. A refusal goes back to the form's own page; a photo kept goes to the person's page, which shows it. It goes with the person's version tag the form was drawn with ({@see RecordTags}).
 */
final readonly class SetPrivatePhoto
{
    /** The form's name on its page. */
    public const string FORM = 'privatePhoto';

    /** The field of the picture. */
    public const string FILE_FIELD = 'photo';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     * @param  AdminFeedback  $feedback  The refusal for the form's page.
     * @param  FileUploads  $uploads  The picture, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the picture.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.privatePhoto.edit', ['personId' => $personId]);
        $file = $request->files->get(self::FILE_FIELD);
        $request->files->remove(self::FILE_FIELD);
        $upload = $this->uploads->read($file, 'Choose a photo, or take one.');
        if ($upload->fault !== null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', [self::FILE_FIELD => $upload->fault]), self::FORM);

            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPersonPrivatePhoto', self::FORM, $backTo);
        }
        $kept = $this->api->setPersonPrivatePhoto($personId, $upload->bytes, $etag);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'setPersonPrivatePhoto', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.people.show', ['personId' => $personId]), 'The private photo was saved.');
    }
}
