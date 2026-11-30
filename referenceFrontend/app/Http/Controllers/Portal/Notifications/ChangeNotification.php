<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonNotificationPreferenceRequest;
use App\ApiClient\Channel;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\NoticeWords;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/notifications/{notificationKey}`: choose the channels one type of notice goes on
 * (docs/design.md NTF-3, `changePersonNotificationPreference`), in the order the form lists them, which
 * is the notice's own, with the version tag of the choice the form was drawn with ({@see RecordTags}); none
 * ticked switches it off. The API refuses a notice that must reach the person
 * left with none, and text without a consent; its words go back to the form's own page. A change saved
 * goes to the Notifications page, which says so.
 */
final readonly class ChangeNotification
{
    /** The form's name on its page. */
    public const string FORM = 'notice';

    /** The field of the boxes ticked, each a channel's value. */
    public const string CHANNELS_FIELD = 'channels';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose choice it is.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The Notifications page and the form's own page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse
    {
        $backTo = $this->urls->route('portal.notifications.edit', ['notificationKey' => $notificationKey]);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePersonNotificationPreference', self::FORM, $backTo);
        }
        $changed = $this->api->changePersonNotificationPreference($token->person->id, $notificationKey, new ChangePersonNotificationPreferenceRequest(self::channels($request)), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePersonNotificationPreference', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.notifications'), NoticeWords::saved($changed->notificationKey, $changed->wanted ? $changed->chosenChannels : []));
    }

    /**
     * The channels ticked, in the order sent, each once; a value that is no channel is left out.
     *
     * @param  Request  $request  The form.
     * @return list<Channel>
     */
    public static function channels(Request $request): array
    {
        $channels = [];
        foreach (FormInput::values($request, self::CHANNELS_FIELD) as $value) {
            $channel = Channel::tryFrom($value);
            if ($channel !== null && ! in_array($channel, $channels, true)) {
                $channels[] = $channel;
            }
        }

        return $channels;
    }
}
