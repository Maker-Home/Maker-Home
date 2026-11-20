{{--
    How the person is told (App\Http\Controllers\Portal\Notifications\ShowNotifications): a table that
    stacks on a phone, one row for each type of notice, named in words and never by its key, with the
    channels it goes on now in the order they are tried, or Off, what holds for it (it must reach them, or
    it goes by every way they have), and Change, which opens the form's own page in a modal; a link to the
    next page where there is one, which redraws the card in place (ShowNotifications::CHOICES). Under it, their consent to texts: given, at which number, with Withdraw,
    an "are you sure"; or not given, with Agree to texts, which opens its form's own page in a modal. A part
    the API refused says so in its place. Every press acts in place (public/assets/parts.js): Edit redraws
    the card of notifications when its modal saves (ShowNotifications::CHOICES), and Agree to texts and
    Withdraw redraw the card of texts (ShowNotifications::TEXTS).
    Withdraw carries the version tag of the consent as the page read it (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Notifications\ShowNotifications')
@use('App\Support\Portal\NoticeWords')
<x-layouts.portal :title="ShowNotifications::TITLE">
    <x-page-header :title="ShowNotifications::TITLE">How we tell you about things: for each type of notification, the ways it reaches you.</x-page-header>
    @include('admin.shared.done')

    <x-card title="Notifications" id="noticesTitle" part="noticeChoices" testid="notices" flush>
        @if ($preferencesRefused !== null)
            <div class="card-body"><x-refusal :refusal="$preferencesRefused" /></div>
        @elseif ($preferences === [])
            <div class="card-body"><x-empty icon="inbox" testid="noNotices">There are no notifications to choose for.</x-empty></div>
        @else
            <x-table :headings="['Notification', 'Sent by', 'Note', 'Edit']" label="Notifications and how each reaches you" actions>
                @foreach ($preferences as $preference)
                    @php
                        $name = NoticeWords::name($preference->notificationKey);
                    @endphp
                    <tr data-testid="notice">
                        <td>{{ $name }}</td>
                        <td data-testid="noticeChannels">{{ NoticeWords::chosen($preference->wanted ? $preference->chosenChannels : []) }}</td>
                        <td data-testid="noticeNote">
                            @if ($preference->everywhere)
                                Goes by every way you have, whatever you choose.
                            @elseif (! $preference->canBeTurnedOff)
                                This is about your own business, so it always reaches you one way.
                            @else
                                You may turn it off.
                            @endif
                        </td>
                        <td>
                            <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.notifications.edit', ['notificationKey' => $preference->notificationKey]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Notifications\ShowNotifications::CHOICES }}">Edit<span class="visually-hidden">: {{ $name }}</span></a>
                        </td>
                    </tr>
                @endforeach
            </x-table>
            @if ($nextCursor !== null)
                <div class="card-footer">
                    <a href="{{ route('portal.notifications', [ShowNotifications::CURSOR_FIELD => $nextCursor]) }}" data-mh-target="{{ \App\Http\Controllers\Portal\Notifications\ShowNotifications::CHOICES }}" data-testid="moreNotices">Show more notifications</a>
                </div>
            @endif
        @endif
    </x-card>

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
                    <a class="btn btn-primary" href="{{ route('portal.notifications.texts') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Notifications\ShowNotifications::TEXTS }}">Agree to texts</a>
                @endif
                <x-confirm-action id="withdrawTexts" testid="withdrawTexts" label="Withdraw your consent" title="Stop all texts to you?"
                                  confirm="Withdraw my consent" :action="route('portal.notifications.texts.withdraw')" method="delete" :target="\App\Http\Controllers\Portal\Notifications\ShowNotifications::TEXTS"
                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Notifications\ShowNotifications::TEXT_FORM, $consent->etag)">
                    <p class="mb-0">No text is sent to you from then on. Notifications that must reach you go by your other ways.</p>
                </x-confirm-action>
            </div>
        @else
            <p data-testid="textConsentNone">You have not agreed to texts. A few notifications about your own business can go by text once you agree.</p>
            <a class="btn btn-primary" href="{{ route('portal.notifications.texts') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Notifications\ShowNotifications::TEXTS }}" data-testid="agreeToTexts">Agree to texts</a>
        @endif
    </x-card>
</x-layouts.portal>
