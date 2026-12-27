<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\NotificationGroup;
use App\ApiClient\NotificationTextConsent;
use App\ApiClient\Refusal;
use App\ApiClient\SetPersonNotificationPreferenceRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\NotificationChoices;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Portal\ChoicesRefusals;
use App\Support\Portal\NoticeGroup;
use App\Support\Portal\NoticeGroups;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/notifications/groups/{group}`: set a group of the person's notifications at once
 * (NTF-3, POR-9): its switch of the notifications they may turn off, and the ways it goes by. The form sends
 * the switch and the boxes as they stand, with the state each was drawn in, so a switch or a box left mixed
 * changes nothing and a box drawn disabled keeps what it held. The person's choices are read again whole
 * (`listPersonNotificationPreferences`, with `readPersonTextConsent` beside it), and {@see NoticeGroups}
 * works out each notification whose choice the press changes, none for a group the person
 * chooses nothing for. Each is sent as a call of its own, in the list's
 * order, with the version tag the form carries for it (`setPersonNotificationPreference`), one for each
 * choice of the group under its key, as the page drew them: saving one choice moves no other's tag. The first
 * refusal stops the rest and is drawn in the group's card; the choices saved before it stay saved, and the
 * group is then drawn from the choices as they stand. The groups are drawn again, in place where script runs.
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
     * @param  ApiClient  $api  Each choice's change.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  NotificationChoices  $choices  Every one of the person's choices.
     * @param  PortalPerson  $person  Whose choices they are.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal after a choice saved, fit to show.
     * @param  UrlGenerator  $urls  The Notifications page.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
        private NotificationChoices $choices,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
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
        foreach ($changes as $at => [$choice, $channels]) {
            $etag = RecordTags::sent($request, $choice->notificationKey);
            if ($etag === null) {
                return $this->outcome->untagged($request, 'setPersonNotificationPreference', $form, $page);
            }
            $sent = $this->api->setPersonNotificationPreference($token->person->id, $choice->notificationKey, new SetPersonNotificationPreferenceRequest($channels), $etag);
            if ($sent instanceof Refusal) {
                return $at === 0 ? $this->outcome->refused($request, $sent, 'setPersonNotificationPreference', $form, $page) : $this->outcome->partlyDone(
                    $request, $this->refusals->forPerson($sent, 'setPersonNotificationPreference'), $form, $page, SeveralCallSave::SOME_SAVED_STALE, false);
            }
        }

        return $this->outcome->shown($request, $page, ShowNotifications::GROUPS);
    }

    /**
     * Whether the group's switch is to be on: on where the form sent it on, off where it did not, and unchanged
     * where its drawn state was mixed and it is left so, or the group has none.
     *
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
     * What each of the group's boxes is to do: tick where the form sent it, keep where its drawn state was mixed
     * or disabled and it is not sent, and clear otherwise.
     *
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
