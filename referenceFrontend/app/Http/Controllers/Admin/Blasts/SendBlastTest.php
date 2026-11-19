<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Blasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SendBlastTestRequest;
use App\ApiClient\WordingVersion;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/blasts/{blastId}/tests`: Send a test email or Send a test text on a blast's page
 * (docs/design.md MSG-4, MSG-8, sendBlastTest): one version of the saved blast, sent at once to the person
 * alone and recorded as a test, with the idempotency key the page drew. The page names nobody else, so the
 * call names no person. A test that could not be sent is the API's refusal, drawn beside its press, and is
 * never said to be sent; the refusal keeps the key that was sent, so after an answer whose outcome is not
 * known the press repeats that sending ({@see IdempotencyKeys}).
 */
final readonly class SendBlastTest
{
    /**
     * The name on its page of the form that sends a test of one version.
     *
     * @param  WordingVersion  $version  The version.
     */
    public static function formOf(WordingVersion $version): string
    {
        return 'test.'.$version->value;
    }

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A press that names no version.
     * @param  UrlGenerator  $urls  The page's address.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the test.
     *
     * @param  Request  $request  The press, with `version` and `idempotencyKey`.
     * @param  string  $blastId  The blast's id, from the path.
     */
    public function __invoke(Request $request, string $blastId): RedirectResponse
    {
        $page = $this->urls->route('admin.blasts.show', ['blastId' => $blastId]);
        $version = WordingVersion::tryFrom(FormInput::sent($request, 'version') ?? '');
        $key = FormInput::filled($request, IdempotencyKeys::FIELD);
        if ($version === null || $key === null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Choose the test to send.'));

            return new RedirectResponse($page, 303);
        }
        $sent = $this->api->sendBlastTest($blastId, new SendBlastTestRequest($version), $key);
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendBlastTest', self::formOf($version), $page);
        }

        return $this->outcome->done($request, $page, 'Sent to you.');
    }
}
