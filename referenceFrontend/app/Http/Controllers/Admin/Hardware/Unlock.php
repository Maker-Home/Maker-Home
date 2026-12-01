<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnlockHardwareRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/hardware/unlock`: unlock the door or tool chosen for the hours and minutes typed
 * (`unlockHardware`, docs/design.md HW-16), with the version tag the form carried for the piece chosen,
 * so the unlock is sent against the piece as the form showed it. The server asks the person to confirm it is them, and the dialog
 * follows. A refusal goes back to the form, the piece kept; an unlock made goes on to the piece's page,
 * which says until when. Opened from a piece's page, the form carries where that page was opened from,
 * and both keep it.
 */
final readonly class Unlock
{
    /** The form's name on its page. */
    public const string FORM = 'unlockHardware';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, on to the piece, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The form's page and the piece's.
     * @param  OrganizationTime  $time  Says until when, in the organization's time.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private OrganizationTime $time,
    ) {}

    /**
     * Unlock it.
     *
     * @param  Request  $request  The form: the piece, the hours and the minutes, and the piece the form was opened for, where it was.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $hardwareId = FormInput::text($request, 'hardwareId');
        $fixed = FormInput::text($request, 'fixed');
        $backTo = $this->urls->route('admin.hardware.unlockForm', $fixed === '' ? [] : ['hardwareId' => $fixed, ...OpenedFrom::keptOrSent($request)]);
        $hours = FormInput::text($request, 'hours');
        $minutes = FormInput::text($request, 'minutes');
        if ($hardwareId === '' || preg_match('/\A\d{1,2}\z/', $hours === '' ? '0' : $hours) !== 1 || preg_match('/\A\d{1,2}\z/', $minutes === '' ? '0' : $minutes) !== 1) {
            return $this->outcome->refusedShown($request, new ShownRefusal('malformed', 'Nothing was unlocked: choose a door or tool, and how long.', $hardwareId === '' ? ['hardwareId' => 'Choose a door or tool.'] : ['seconds' => 'Type whole hours and minutes.']), self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request, $hardwareId);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'unlockHardware', self::FORM, $backTo);
        }
        $seconds = (int) $hours * 3600 + (int) $minutes * 60;
        $unlocked = $this->api->unlockHardware($hardwareId, new UnlockHardwareRequest($seconds), $etag);
        if ($unlocked instanceof Refusal) {
            return $this->outcome->refused($request, $unlocked, 'unlockHardware', self::FORM, $backTo, ['hardwareId' => $hardwareId]);
        }
        $until = $unlocked->unlock === null ? '' : ' until '.\DateTimeImmutable::createFromInterface($unlocked->unlock->endsAt)->setTimezone($this->time->zone())->format('g:i A');

        return $this->outcome->done($request, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), $unlocked->name.' is unlocked'.$until.'. Anyone can use it, and nobody is recorded.');
    }
}
