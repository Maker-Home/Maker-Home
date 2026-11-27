<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/hardware/releases`: Upload, on the form Add release opens from the card Releases of the
 * Hardware page ({@see ShowUploadHardwareRelease}, docs/design.md HW-15): send a program for a type that
 * takes releases at the version typed, with `uploadHardwareRelease`, its bytes as the body of the call as
 * they came, and back to the Hardware page, which says so, or to the form, which draws the refusal in the
 * server's words. The type, the version and the file are checked for being
 * there and nothing more: the server decides the rest. Uploading asks a recent reauthentication, so the
 * person may first confirm it is them; a file is kept in no session, so the form that waited for the
 * dialog comes back without it, and the person is asked to choose it again.
 */
final readonly class UploadHardwareRelease
{
    /** The form's name, as its refusal names it. */
    public const string FORM = 'releaseUpload';

    /** The field of the type. */
    public const string TYPE_FIELD = 'type';

    /** The field of the version. */
    public const string VERSION_FIELD = 'version';

    /** The field of the program. */
    public const string FILE_FIELD = 'program';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FileUploads  $uploads  The program, as it arrived.
     * @param  FormOutcome  $outcome  Back to the Hardware page or the form, or on to the dialog that confirms it is you.
     * @param  AdminFeedback  $feedback  A refusal before the API is asked.
     * @param  UrlGenerator  $urls  The Hardware page and the form's own.
     */
    public function __construct(
        private ApiClient $api,
        private FileUploads $uploads,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the type, the version and the program.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('admin.hardware.index');
        $back = $this->urls->route('admin.hardware.releases.new');
        $type = HardwareType::tryFrom(FormInput::filled($request, self::TYPE_FIELD) ?? '');
        $version = FormInput::filled($request, self::VERSION_FIELD);
        $upload = $this->uploads->read($request->files->get(self::FILE_FIELD), Reauthentications::wasResumed($request)
            ? 'You confirmed it is you. Choose the file again, then press Upload.'
            : 'Choose the program to upload.');
        $request->files->remove(self::FILE_FIELD);
        $fields = array_filter([
            self::TYPE_FIELD => $type === null || ! $type->takesReleases() ? 'Choose a type.' : null,
            self::FILE_FIELD => $upload->fault,
            self::VERSION_FIELD => $version === null ? 'Give its version, such as 0.4.0.' : null,
        ]);
        if ($fields !== [] || $type === null || $version === null) {
            return $this->refused($request, new ShownRefusal(RefusalCode::Malformed->value, count($fields) === 1 ? (string) reset($fields) : 'Some of what you entered is not right.', $fields), $back);
        }
        $uploaded = $this->api->uploadHardwareRelease($type, $version, $upload->bytes);
        if ($uploaded instanceof Refusal) {
            return $this->outcome->refused($request, $uploaded, 'uploadHardwareRelease', self::FORM, $back, ['hardwareType' => $type->value, 'releaseVersion' => $version]);
        }

        return $this->outcome->done($request, $page, 'Release '.$uploaded->version.' was uploaded.');
    }

    /**
     * Back to the form's own page ({@see ShowUploadHardwareRelease}) with a refusal made here, and the type
     * and version put back.
     *
     * @param  Request  $request  The form.
     * @param  ShownRefusal  $refusal  What is wrong.
     * @param  string  $back  The form's own page.
     */
    private function refused(Request $request, ShownRefusal $refusal, string $back): RedirectResponse
    {
        $this->feedback->refused($refusal, self::FORM);
        $request->flashOnly([self::TYPE_FIELD, self::VERSION_FIELD]);

        return new RedirectResponse($back, 303);
    }
}
