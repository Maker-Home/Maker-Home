{{--
    How the person is told (App\Http\Controllers\Portal\Notifications\ShowNotifications): one card for each
    group of their notifications ($groups, App\Support\Portal\NoticeGroups), with its title and the line that
    says what is in it. Each card's form holds the group's one switch for the notifications the person may
    turn off, with a hint that counts them, or Always on where none may be; the ways it goes by, a box for
    each channel its notifications use, a chat direct message named by the chat service that carries it
    ($chat, null while none is on): ticked, clear or half ticked where its notifications disagree, ticked and
    disabled where clearing it would leave a notification that must reach the person with none, and Text
    disabled until they agree to texts ($textable); and a note of those that go by every way whatever is
    chosen. The switch and each box send the form as they change (data-mh-send-on-change), with the state
    each was drawn in, and redraw the groups in place, one part (ShowNotifications::GROUPS,
    App\Http\Controllers\Portal\Notifications\ChangeNotificationGroup);
    with script off a Save sends it. Under the form every notification of the group stands in a table that
    stacks on a phone, named in words and never by its key, with the ways it goes now in the order they are
    tried, or Off, Always on where it must reach them, and Edit, which opens its form's own page in a modal
    and redraws the groups when it saves. A refusal of a group's press is drawn in its card. Under the groups,
    their consent to texts: given, at which number, with Withdraw, an "are you sure"; or not given, with
    Agree to texts, which opens its form's own page in a modal; both redraw the card of texts
    and the groups (ShowNotifications::TEXTS_AND_GROUPS), whose Text box the consent opens or closes. Withdraw carries the version tag of the consent as the page read it
    (App\Support\Admin\RecordTags). A part the API refused says so in its place.
--}}
@use('App\ApiClient\Channel')
@use('App\Http\Controllers\Portal\Notifications\ChangeNotificationGroup')
@use('App\Http\Controllers\Portal\Notifications\ShowNotifications')
@use('App\Support\Admin\SystemWords')
@use('App\Support\Portal\NoticeGroups')
@use('App\Support\Portal\NoticeWords')
<x-layouts.portal :title="ShowNotifications::TITLE">
    <x-page-header :title="ShowNotifications::TITLE">How we tell you about things. Choose the ways each group reaches you, or set one notification by itself.</x-page-header>

    <div id="{{ \App\Http\Controllers\Portal\Notifications\ShowNotifications::GROUPS }}" data-mh-part>
    @if ($preferencesRefused !== null || $groups === [])
        <x-card title="Notifications" id="noticesTitle" testid="notices">
            @if ($preferencesRefused !== null)
                <x-refusal :refusal="$preferencesRefused" />
            @else
                <x-empty icon="inbox" testid="noNotices">There are no notifications to choose for.</x-empty>
            @endif
        </x-card>
    @endif

    @foreach ($groups as $group)
        @php
            $part = $group->part();
            $total = count($group->preferences);
            $refusal = $faults->refusalFor($group->form());
        @endphp
        <x-card :title="NoticeWords::groupTitle($group->group)" :id="$part.'Title'" :subtitle="NoticeWords::groupLine($group->group)" testid="noticeGroup" flush>
            <div class="card-body">
                @if ($refusal !== null)
                    <x-refusal :refusal="$refusal" />
                @endif
                <form method="post" action="{{ route('portal.notifications.groups.change', ['group' => $group->group->value]) }}" data-mh-target="{{ \App\Http\Controllers\Portal\Notifications\ShowNotifications::GROUPS }}" data-testid="noticeGroupForm">
                    @csrf
                    @method('put')
                    <div class="row g-4">
                        <div class="col-12 col-lg-4">
                            <fieldset class="mb-0">
                                <legend class="form-label float-none">Optional notifications</legend>
                                @if ($group->switch === null)
                                    <input type="hidden" name="{{ ChangeNotificationGroup::DRAWN_SWITCH_FIELD }}" value="none">
                                    <x-status tone="success" data-testid="noticeGroupAlwaysOn">Always on</x-status>
                                    <div class="form-hint mt-1">None of these can be turned off. Each is about your own business, so it always reaches you one way.</div>
                                @else
                                    @php
                                        $others = $total - $group->switchable;
                                        $hint = SystemWords::number($group->switchable).' of '.SystemWords::number($total).' can be turned off.'
                                            .($others > 0 ? ' The other '.SystemWords::number($others).' are about your own business and always reach you one way.' : '')
                                            .($group->switch === NoticeGroups::MIXED ? ' '.SystemWords::number($group->switchedOn).' of them are on now: set them one by one below, or all at once here.' : '');
                                    @endphp
                                    <input type="hidden" name="{{ ChangeNotificationGroup::DRAWN_SWITCH_FIELD }}" value="{{ $group->switch }}">
                                    <x-field type="switch" :id="$part.'-optional'" :field="ChangeNotificationGroup::SWITCH_FIELD" :value="ChangeNotificationGroup::ON"
                                             label="Send the ones you may turn off" :checked="$group->switch === NoticeGroups::ON" :mixed="$group->switch === NoticeGroups::MIXED"
                                             :hint="$hint" testid="noticeGroupSwitch" data-mh-send-on-change />
                                @endif
                            </fieldset>
                        </div>
                        <div class="col-12 col-lg-4">
                            <fieldset class="mb-0">
                                <legend class="form-label float-none">Send by</legend>
                                @foreach ($group->channels as $box)
                                    @php
                                        $value = $box->channel->value;
                                        $words = NoticeWords::channel($box->channel, $chat);
                                        $needsConsent = $box->channel === Channel::Text && ! $textable;
                                        $drawn = $needsConsent ? NoticeGroups::KEEP : $box->state;
                                        $notes = [];
                                        if ($needsConsent) {
                                            $notes[] = 'Agree to texts below first.';
                                        } elseif ($box->locked) {
                                            $notes[] = 'Some of these must reach you one way. Tick another way first to stop this one.';
                                        } elseif ($box->state === NoticeGroups::MIXED) {
                                            $notes[] = 'Mixed: some of these go this way and some do not, as you set them below. Ticking here sets every one.';
                                        }
                                        if ($box->alone > 0) {
                                            $notes[] = SystemWords::number($box->alone).' of these go by '.($box->channel === Channel::ChatDirectMessage ? $words : mb_strtolower($words)).' alone, whatever you tick.';
                                        }
                                    @endphp
                                    <input type="hidden" name="{{ ChangeNotificationGroup::DRAWN_CHANNELS_FIELD }}[{{ $value }}]" value="{{ $drawn }}">
                                    @if ($box->locked && ! $needsConsent)
                                        <input type="hidden" name="{{ ChangeNotificationGroup::CHANNELS_FIELD }}[]" value="{{ $value }}">
                                    @endif
                                    <x-field type="checkbox" :id="$part.'-channel-'.$value" :field="ChangeNotificationGroup::CHANNELS_FIELD" :name="ChangeNotificationGroup::CHANNELS_FIELD.'[]'" :value="$value"
                                             :label="$words" :checked="$box->state === NoticeGroups::ON && ! $needsConsent" :mixed="$box->state === NoticeGroups::MIXED && ! $needsConsent"
                                             :disabled="$needsConsent || $box->locked" :hint="$notes === [] ? null : implode(' ', $notes)" testid="noticeGroupChannel" data-mh-send-on-change />
                                @endforeach
                            </fieldset>
                        </div>
                        @if ($group->everywhere > 0)
                            <div class="col-12 col-lg-4">
                                <p class="form-label mb-1">Note</p>
                                <p class="mb-0" data-testid="noticeGroupNote">{{ SystemWords::number($group->everywhere) }} of these go by every way you have, whatever you tick, and by email to both your addresses where you keep a separate one for messages.</p>
                            </div>
                        @endif
                    </div>
                    <noscript>
                        <div class="mt-3">
                            <x-button variant="primary" :of="NoticeWords::groupTitle($group->group)" testid="noticeGroupSave">Save</x-button>
                        </div>
                    </noscript>
                </form>
            </div>
            <x-table :headings="['Notification', 'Sent by', 'Standing', 'Edit']" :label="NoticeWords::groupTitle($group->group).': each notification and how it reaches you'" actions>
                @foreach ($group->preferences as $preference)
                    @php
                        $name = NoticeWords::name($preference->notificationKey, $group->group);
                    @endphp
                    <tr data-testid="notice">
                        <td>{{ $name }}</td>
                        <td data-testid="noticeChannels">{{ NoticeWords::chosen($preference->wanted ? $preference->chosenChannels : [], $chat) }}</td>
                        <td data-testid="noticeNote">
                            @if ($preference->everywhere)
                                Always on, every way
                            @elseif (! $preference->canBeTurnedOff)
                                Always on
                            @else
                                You may turn it off
                            @endif
                        </td>
                        <td>
                            <x-button small :href="route('portal.notifications.edit', ['notificationKey' => $preference->notificationKey])" :of="$name" modal :target="\App\Http\Controllers\Portal\Notifications\ShowNotifications::GROUPS">Edit</x-button>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        </x-card>
    @endforeach
    </div>

    <x-card title="Texts" id="textsTitle" part="textConsentCard" testid="textConsent">
        @if ($faults->refusalFor(ShowNotifications::TEXT_FORM) !== null)
            <x-refusal :refusal="$faults->refusalFor(ShowNotifications::TEXT_FORM)" />
        @endif
        @if ($consentRefused !== null)
            <x-refusal :refusal="$consentRefused" />
        @elseif ($consent->consented)
            <p data-testid="textConsentGiven">You agreed to texts at {{ $consent->phone }}.</p>
            @if (! $consent->mayBeTexted)
                <p class="text-warning" data-testid="textConsentStopped">That is no longer your confirmed phone number, so no texts are sent. Agree again at your number to have them sent.</p>
            @endif
            <div class="d-flex flex-wrap gap-2">
                @if (! $consent->mayBeTexted)
                    <x-button variant="primary" :href="route('portal.notifications.texts')" modal :target="\App\Http\Controllers\Portal\Notifications\ShowNotifications::TEXTS_AND_GROUPS">Agree to texts</x-button>
                @endif
                <x-confirm-action id="withdrawTexts" testid="withdrawTexts" label="Withdraw your consent" title="Stop all texts to you?"
                                  confirm="Withdraw my consent" :action="route('portal.notifications.texts.withdraw')" method="delete" :target="\App\Http\Controllers\Portal\Notifications\ShowNotifications::TEXTS_AND_GROUPS"
                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Notifications\ShowNotifications::TEXT_FORM, $consent->etag)">
                    <p class="mb-0">No text is sent to you from then on. Notifications that must reach you go by your other ways.</p>
                </x-confirm-action>
            </div>
        @else
            <p data-testid="textConsentNone">You have not agreed to texts. A few notifications about your own business can go by text once you agree.</p>
            <x-button variant="primary" :href="route('portal.notifications.texts')" modal :target="\App\Http\Controllers\Portal\Notifications\ShowNotifications::TEXTS_AND_GROUPS" testid="agreeToTexts">Agree to texts</x-button>
        @endif
    </x-card>
</x-layouts.portal>
