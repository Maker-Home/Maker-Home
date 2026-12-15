{{--
    The card Reviews of the Event settings page's tab Defaults (docs/design.md ADM-21, EVT-47), inside the
    tab's one form: $tab the tab, $cardSettings every setting of the tab as readSetting answered it, by key,
    $maySet whether the person may change settings, and $faults the page's faults. It holds the switch Ask
    attendees for a review, the setting classReviewsAsked
    (App\Http\Controllers\Admin\Events\EventTermsDefaults::REVIEWS), after a hidden `0`, with its value as
    drawn and its type (the tab's form carries its tag), so the tab's Save sends it where it was switched otherwise. Without
    the permission to change settings it is drawn disabled with the kit's sentence.
--}}
@use('App\Http\Controllers\Admin\Events\EventTermsDefaults')
@use('App\Support\Admin\Events\EventSettingCards')
@use('App\ApiClient\SettingType')
@php
    $tabForm = EventSettingCards::form($tab);
    $key = EventTermsDefaults::REVIEWS;
    $reviews = $cardSettings[$key];
    $cardId = EventSettingCards::id($card);
@endphp
<x-card title="Reviews" :id="$cardId.'Title'" :level="3" :testid="$cardId">
    <input type="hidden" name="{{ EventSettingCards::DRAWN }}[{{ $key }}]" value="{{ EventSettingCards::drawn($reviews->value === true) }}">
    <input type="hidden" name="{{ EventSettingCards::TYPE }}[{{ $key }}]" value="{{ SettingType::Boolean->value }}">
    <input type="hidden" name="{{ $key }}" value="0">
    <x-field :form="$tabForm" :faults="$faults" :field="$key" :id="$cardId.'-'.$key" label="Ask attendees for a review" type="switch" value="1" :checked="$reviews->value === true"
             hint="When attendance is handed in, each person checked in is asked for a review by their chosen channels." :no-permission="! $maySet" :testid="$cardId.'-'.$key" />
</x-card>
