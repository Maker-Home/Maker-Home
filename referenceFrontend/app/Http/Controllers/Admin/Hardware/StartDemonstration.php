<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\StartHardwareDemonstrationRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\ReaderDemonstrations;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/hardware/{hardwareId}/demonstration`: put a reader in a demonstration, in place of any
 * it was in (`startHardwareDemonstration`, docs/design.md R576, D240). The demonstration is the one
 * chosen, or the name typed where another was chosen; its end is the moment typed, in the organization's
 * time, or none, and the server then sets its own. The server asks the person to confirm it is them, and
 * the dialog follows.
 *
 * The form is a page of its own ({@see ShowStartDemonstration}), which the Hardware page opens in a
 * modal. A refusal goes back to that page; a demonstration started goes on to the Hardware page, which
 * says so.
 */
final readonly class StartDemonstration
{
    /** The form's name on its page. */
    public const string FORM = 'startDemonstration';

    /** The choice that says another name is typed. */
    public const string ANOTHER = 'another';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, on to the hardware, or on to the dialog that confirms it is you.
     * @param  AdminFeedback  $feedback  Where a refusal found before the API is asked is kept for the form.
     * @param  OrganizationTime  $time  Reads the end typed.
     * @param  UrlGenerator  $urls  The Hardware page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private OrganizationTime $time,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start the demonstration.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $hardwareId  The reader's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.hardware.demonstration', ['hardwareId' => $hardwareId]);
        $chosen = FormInput::text($request, 'choice');
        $name = $chosen === self::ANOTHER || $chosen === '' ? trim(FormInput::text($request, 'otherName')) : $chosen;
        $endsAt = $this->time->fromField(FormInput::text($request, 'endsAt'), 'endsAt');
        if ($name === '' || $endsAt instanceof ShownRefusal) {
            $refusal = $endsAt instanceof ShownRefusal ? $endsAt : new ShownRefusal('malformed', 'Nothing was changed: choose a demonstration, or type its name.', ['name' => 'Choose a demonstration, or type its name.']);
            $this->feedback->refused($refusal, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'startHardwareDemonstration', self::FORM, $backTo);
        }
        $set = $this->api->startHardwareDemonstration($hardwareId, new StartHardwareDemonstrationRequest($name, $endsAt ?? Omitted::Field), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'startHardwareDemonstration', self::FORM, $backTo, ['hardwareId' => $hardwareId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.hardware.index'), $set->name.' is showing the demonstration '.ReaderDemonstrations::titleOf($name).'. It lets nobody in until the demonstration ends.');
    }
}
