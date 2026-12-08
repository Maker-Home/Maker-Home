<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\BatchChangePersonNotificationPreferencesRequest;
use App\ApiClient\BatchChangePersonNotificationPreferencesRequestChanges;
use App\ApiClient\CurrentToken;
use App\ApiClient\NotificationGroup;
use App\ApiClient\NotificationTextConsent;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\NotificationChoices;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\ChoicesRefusals;
use App\Support\Portal\NoticeGroup;
use App\Support\Portal\NoticeGroups;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/notifications/groups/{group}`: set a group of the person's notifications at once (docs/design.md
 * NTF-3, POR-9): its switch of the notifications they may turn off, and the ways it goes by. The form sends
 * the switch and the boxes as they stand, with the state each was drawn in, so a switch or a box left mixed
 * changes nothing and a box drawn disabled keeps what it held. The person's choices are read again whole
 * (`listPersonNotificationPreferences`, with `readPersonTextConsent` beside it), and {@see NoticeGroups}
 * works out each notification whose choice the press changes, which one batch writes, each with the version
 * tag the list gave it (`batchChangePersonNotificationPreferences`). The API's refusal is drawn in the group's
 * card. The groups are drawn again, in place where script runs.
 */
final readonly class ChangeNotificationGroup
{
    /** The field of the switch, sent with {@see self::ON} where it is on. */
    public const string SWITCH_FIELD = 'optional';

    /** The value the switch sends where it is on. */
    public const string ON = 'on';

    /** The field that holds the state the switch was drawn in. */
    public const string DRAWN_SWITCH_FIELD = 'drawnOptional';

    /** The field of the boxes ticked, each a channel's value. */
    public const string CHANNELS_FIELD = 'channels';

    /** The field that holds, for each channel, the state its box was drawn in. */
    public const string DRAWN_CHANNELS_FIELD = 'drawnChannels';

    /**
     * @param  ApiClient  $api  The batch.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  NotificationChoices  $choices  Every one of the person's choices.
     * @param  PortalPerson  $person  Whose choices they are.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The Notifications page.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
        private NotificationChoices $choices,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The group's form.
     * @param  string  $group  The group, as the server names it.
     */
    public function __invoke(Request $request, string $group): RedirectResponse
    {
        $name = NotificationGroup::from($group);
        $form = 'noticeGroup-'.$name->value;
        $page = $this->urls->route('portal.notifications');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', $form, $page);
        }
        $first = $this->choices->ask($token->person->id);
        $consent = $this->pool->readPersonTextConsent($token->person->id)->answer();
        $preferences = $this->choices->every($token->person->id, $first);
        if ($preferences instanceof Refusal) {
            return $this->outcome->refused($request, $preferences, 'listPersonNotificationPreferences', $form, $page);
        }
        $now = NoticeGroups::find(NoticeGroups::fold($preferences), $name);
        if (! $now instanceof NoticeGroup) {
            return $this->outcome->refused($request, ChoicesRefusals::noSuchNotice(), 'listPersonNotificationPreferences', $form, $page);
        }
        $changes = NoticeGroups::changes($now, self::switchOn($request, $now), self::boxes($request, $now), $consent instanceof NotificationTextConsent && $consent->mayBeTexted);
        if ($changes !== []) {
            $sent = $this->api->batchChangePersonNotificationPreferences($token->person->id, new BatchChangePersonNotificationPreferencesRequest(array_map(
                static fn (array $change): BatchChangePersonNotificationPreferencesRequestChanges => new BatchChangePersonNotificationPreferencesRequestChanges($change[0]->notificationKey, $change[0]->etag, $change[1]),
                $changes,
            )));
            if ($sent instanceof Refusal) {
                return $this->outcome->refused($request, $sent, 'batchChangePersonNotificationPreferences', $form, $page);
            }
        }

        return $this->outcome->shown($request, $page, ShowNotifications::GROUPS);
    }

    /**
     * Whether the group's switch is to be on: on where it was sent on, off where it was not, and unchanged where
     * it was drawn mixed and left so, or the group has none.
     *
     * @param  Request  $request  The form.
     * @param  NoticeGroup  $group  The group as it stands.
     */
    private static function switchOn(Request $request, NoticeGroup $group): ?bool
    {
        if ($group->switch === null) {
            return null;
        }
        if (FormInput::text($request, self::SWITCH_FIELD) === self::ON) {
            return true;
        }

        return FormInput::text($request, self::DRAWN_SWITCH_FIELD) === NoticeGroups::MIXED ? null : false;
    }

    /**
     * What each of the group's boxes is to do: tick where it was sent, keep where it was drawn mixed or disabled
     * and is not sent, and clear otherwise.
     *
     * @param  Request  $request  The form.
     * @param  NoticeGroup  $group  The group as it stands.
     * @return array<string, string>
     */
    private static function boxes(Request $request, NoticeGroup $group): array
    {
        $ticked = FormInput::values($request, self::CHANNELS_FIELD);
        $drawn = FormInput::group($request, self::DRAWN_CHANNELS_FIELD);
        $boxes = [];
        foreach ($group->channels as $channel) {
            $value = $channel->channel->value;
            $was = is_string($drawn[$value] ?? null) ? $drawn[$value] : NoticeGroups::KEEP;
            $boxes[$value] = in_array($value, $ticked, true) ? NoticeGroups::ON : (in_array($was, [NoticeGroups::MIXED, NoticeGroups::KEEP], true) ? NoticeGroups::KEEP : NoticeGroups::OFF);
        }

        return $boxes;
    }
}
