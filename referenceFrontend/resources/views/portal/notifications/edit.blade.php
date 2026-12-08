{{--
    The form that chooses the channels one type of notice goes on
    (App\Http\Controllers\Portal\Notifications\ShowNotificationForm): a form's own page (<x-modal-page>),
    which the Notifications page opens in a modal over itself. One box for each channel the notice may go
    on, in its own order, ticked for those chosen. For a notice that must reach the person with one
    channel chosen ($locked), that box is ticked and cannot be cleared, a hidden field still sends it, and
    a line says to tick another first. Text is offered only where the person may be texted
    ($textable), unless it is chosen already, so it can be cleared. A refusal comes back here in the
    API's words. A chat direct message is named by the chat service that carries it ($chat, null while none
    is on). The form carries $etag, the version tag of the choice it was drawn with, as the list of
    the person's choices gave it (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Notifications\ChangeNotification')
@use('App\ApiClient\Channel')
@use('App\Support\Portal\NoticeWords')
@php
    $chosen = array_map(NoticeWords::value(...), $preference->wanted ? $preference->chosenChannels : []);
    $ticked = $faults->form === ChangeNotification::FORM ? (array) old(ChangeNotification::CHANNELS_FIELD, []) : $chosen;
@endphp
<x-layouts.portal :title="$name" width="reading">
    <x-modal-page :title="$name" id="notice" testid="noticeForm" save="Save" method="put"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor(ChangeNotification::FORM)" :etag="$etag"
                  line="Choose the ways this notification reaches you. It is tried in the order shown.">
        <fieldset class="mb-0">
            <legend class="form-label">Send it by</legend>
            @foreach ($preference->channels as $channel)
                @php
                    $value = NoticeWords::value($channel);
                    $boxId = 'noticeChannel-'.$value;
                    $isLocked = $locked === $value;
                    $isText = $channel === Channel::Text;
                    $offered = ! $isText || $textable || in_array($value, $chosen, true);
                @endphp
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="{{ $boxId }}" value="{{ $value }}"
                           @if ($isLocked) disabled checked @else name="{{ ChangeNotification::CHANNELS_FIELD }}[]" @endif
                           @if (! $isLocked && in_array($value, $ticked, true)) checked @endif
                           @if (! $offered) disabled @endif
                           @if ($isLocked || ! $offered) aria-describedby="{{ $boxId }}-hint" @endif>
                    <label class="form-check-label" for="{{ $boxId }}">{{ NoticeWords::channel($channel, $chat) }}</label>
                    @if ($isLocked)
                        <input type="hidden" name="{{ ChangeNotification::CHANNELS_FIELD }}[]" value="{{ $value }}">
                        <div class="form-hint" id="{{ $boxId }}-hint" data-testid="noticeLocked">This notification is about your own business, so it always reaches you one way. Tick another way first to stop this one.</div>
                    @elseif (! $offered)
                        <div class="form-hint" id="{{ $boxId }}-hint" data-testid="noticeTextNeedsConsent">Agree to texts on the Notifications page first.</div>
                    @endif
                </div>
            @endforeach
        </fieldset>
        @if ($preference->everywhere)
            <p class="form-hint mt-2 mb-0">This notification goes by every way you have, whatever you choose here.</p>
        @elseif ($preference->canBeTurnedOff)
            <p class="form-hint mt-2 mb-0">Clear every box to turn it off.</p>
        @endif
    </x-modal-page>
</x-layouts.portal>
