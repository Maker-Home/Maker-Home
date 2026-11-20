<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/onboarding/{personId}/orientationPhoto`: keep the picture taken or chosen at onboarding as
 * the person's orientation photo, in place of the one they had (docs/design.md MEM-22, MEM-13, MEM-18,
 * setPersonOrientationPhoto). Its bytes go to the API as they came, which reads their type from them and
 * refuses a file that is no picture it takes, or too large, in its own words; the frontend keeps nothing
 * of it, and takes the file off the request before anything is flashed back. Saved, the browser goes to
 * the person's page, which shows it; a refusal goes back to the form.
 */
final readonly class SetOrientationPhoto
{
    /** The form's name on its page. */
    public const string FORM = 'onboardingOrientationPhoto';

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
        $backTo = $this->urls->route('portal.onboarding.orientationPhoto.edit', ['personId' => $personId]);
        $file = $request->files->get(self::FILE_FIELD);
        $request->files->remove(self::FILE_FIELD);
        $upload = $this->uploads->read($file, 'Take a photo, or choose one.');
        if ($upload->fault !== null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', [self::FILE_FIELD => $upload->fault]), self::FORM);

            return new RedirectResponse($backTo, 303);
        }
        $kept = $this->api->setPersonOrientationPhoto($personId, $upload->bytes);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'setPersonOrientationPhoto', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.onboarding.person', ['personId' => $personId]), 'Photo saved.');
    }
}
