<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Blasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SendBlastRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/blasts/{blastId}/send`: Send now or Schedule, from the window that sends a blast
 * (docs/design.md MSG-4, MSG-5, MSG-7, API-10, sendBlast). When is Now, sent as no time, or At a set time,
 * the date and time typed read in the organization's time. The press must be the one When asks for, so
 * with script off, where both presses are drawn, Schedule never sends at once and Send now never waits.
 * The API asks for a recent reauthentication: the browser then goes to the dialog that confirms it is
 * you, whose one answer sends this form again as it was typed ({@see FormOutcome::refused()}). Done, the
 * browser goes back to the blast's page, which the modal redraws in place, saying it was sent or when it
 * is scheduled for. Refused, the window is drawn again with the refusal in the API's words beside its
 * form, and the time typed put back.
 */
final readonly class SendBlast
{
    /** The form's name on its page. */
    public const string FORM = 'send';

    /** When's choice that sends it now. */
    public const string NOW = 'now';

    /** When's choice that sends it at a set time. */
    public const string LATER = 'later';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the time typed and says the time scheduled.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     * @param  UrlGenerator  $urls  The window and the blast's page.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Order the send.
     *
     * @param  Request  $request  The form, with `when`, `sendAt` for a set time, and `press` where Schedule
     *                            was pressed; Send now, the window's Save, sends none.
     * @param  string  $blastId  The blast's id, from the path.
     */
    public function __invoke(Request $request, string $blastId): RedirectResponse
    {
        $window = $this->urls->route('admin.blasts.send', ['blastId' => $blastId]);
        $when = FormInput::text($request, 'when');
        $press = FormInput::sent($request, 'press') ?? self::NOW;
        if (! in_array($when, [self::NOW, self::LATER], true)) {
            return $this->back($request, $window, new ShownRefusal(RefusalCode::Malformed->value, 'Choose when to send it.', ['when' => 'Choose Now or At a set time.']));
        }
        if ($press !== $when) {
            return $this->back($request, $window, new ShownRefusal(RefusalCode::Malformed->value, $when === self::NOW ? 'Press Send now to send it now.' : 'Press Schedule to send it at the time you chose.'));
        }
        $sendAt = null;
        if ($when === self::LATER) {
            $sendAt = $this->time->fromField(FormInput::text($request, 'sendAt'), 'sendAt');
            if ($sendAt instanceof ShownRefusal) {
                return $this->back($request, $window, $sendAt);
            }
            if ($sendAt === null) {
                return $this->back($request, $window, new ShownRefusal(RefusalCode::Malformed->value, 'Give the date and time to send it at.', ['sendAt' => 'Give a date and a time.']));
            }
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'sendBlast', self::FORM, $window);
        }
        $ordered = $this->api->sendBlast($blastId, new SendBlastRequest($sendAt), $etag);
        if ($ordered instanceof Refusal) {
            return $this->outcome->refused($request, $ordered, 'sendBlast', self::FORM, $window, ['blastId' => $blastId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.blasts.show', ['blastId' => $blastId]), $sendAt === null
            ? 'Sent.'
            : 'Scheduled for '.$this->time->show($ordered->sendAt ?? $sendAt).'.');
    }

    /**
     * Back to the window with a fault found here, before anything was asked of the API.
     *
     * @param  Request  $request  The form.
     * @param  string  $window  The window's address.
     * @param  ShownRefusal  $refusal  The fault.
     */
    private function back(Request $request, string $window, ShownRefusal $refusal): RedirectResponse
    {
        $this->feedback->refused($refusal, self::FORM);
        $request->flashExcept(['_token']);

        return new RedirectResponse($window, 303);
    }
}
