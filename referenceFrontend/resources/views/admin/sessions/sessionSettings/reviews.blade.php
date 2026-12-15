{{--
    The card Reviews of the Session settings page's tab Defaults (docs/design.md ADM-21, EVT-47), inside the
    tab's one form: $tab the tab, $cardSettings every setting of the tab as readSetting answered it, by key,
    $maySet whether the person may change settings, and $faults the page's faults. It holds the switch Ask
    attendees for a review, the setting reviewsAsked
    (App\Http\Controllers\Admin\Sessions\SessionTermsDefaults::REVIEWS), after a hidden `0`, with its value as
    drawn and its type (the tab's form carries its tag), so the tab's Save sends it where it was switched otherwise. Without
    the permission to change settings it is drawn disabled with the kit's sentence.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionTermsDefaults')
@use('App\Support\Admin\Sessions\SessionSettingCards')
@use('App\ApiClient\SettingType')
@php
    $tabForm = SessionSettingCards::form($tab);
    $key = SessionTermsDefaults::REVIEWS;
    $reviews = $cardSettings[$key];
    $cardId = SessionSettingCards::id($card);
@endphp
<x-card title="Reviews" :id="$cardId.'Title'" :level="2" :testid="$cardId">
    <input type="hidden" name="{{ SessionSettingCards::DRAWN }}[{{ $key }}]" value="{{ SessionSettingCards::drawn($reviews->value === true) }}">
    <input type="hidden" name="{{ SessionSettingCards::TYPE }}[{{ $key }}]" value="{{ SettingType::Boolean->value }}">
    <input type="hidden" name="{{ $key }}" value="0">
    <x-field :form="$tabForm" :faults="$faults" :field="$key" :id="$cardId.'-'.$key" label="Ask attendees for a review" type="switch" value="1" :checked="$reviews->value === true"
             hint="When attendance is handed in, each person checked in is asked for a review by their chosen channels." :no-permission="! $maySet" :testid="$cardId.'-'.$key" />
</x-card>
