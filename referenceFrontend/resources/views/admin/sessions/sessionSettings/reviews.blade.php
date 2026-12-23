{{--
    The card Reviews of the Session settings page's tab Defaults, inside the tab's one form: the switch Ask
    attendees for a review, after a hidden `0` (ADM-21, EVT-47). $tab is the tab, $cardSettings every setting of
    the tab as read, by key, $maySet whether the person may change settings, the switch drawn disabled with the
    kit's sentence where not, and $faults the page's faults. The switch carries its value as drawn and its type,
    so the tab's Save sends it only when it is switched otherwise.
--}}
@use('App\Support\Admin\Sessions\SessionTermsSettings')
@use('App\Support\Admin\Sessions\SessionSettingCards')
@use('App\ApiClient\SettingType')
@php
    $tabForm = SessionSettingCards::form($tab);
    $key = SessionTermsSettings::REVIEWS;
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
