{{--
    The form that accepts an offer to teach a course (App\Http\Controllers\Admin\ClassDemand\ShowAcceptOffer,
    EVT-18, EVT-20, EVT-25), a form's own page (<x-modal-page>): the course and the instructor ($offer);
    how many people are interested in the course and the days and times that suit most of them, where
    $demand, the course's demand, is given (ClassDemandWords); Start,
    one of the starts offered or another, typed; End, needed where the course states no length ($length,
    null for none) and otherwise left empty for its length; Area, a choice among $areas (what
    listEventAreas gave, or a ShownRefusal), or none yet; and Accept. A double booking is the warning the
    admin's event form shows (admin.events.doubleBooking), with Accept anyway beside Accept, which sends
    the same with the double booking allowed; it is a submit button with a name and a value, so it works
    with script off. Every other refusal is drawn at the top in the server's words and at each field it
    names, with what was chosen and typed kept. $idempotencyKey is the key the form sends.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\ClassDemand\AcceptOffer')
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
@use('App\Http\Controllers\Admin\ClassDemand\ShowAcceptOffer')
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Api\ShownRefusal')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = AcceptOffer::form($offer->id);
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $refused = $faults->form === $form;
    $starts = [];
    foreach ($offer->starts as $start) {
        $starts[$start->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)] = $organization->show($start);
    }
    $starts[AcceptOffer::TYPED] = 'Another start';
    $startNow = $refused && is_string(old('start')) ? old('start') : (string) array_key_first($starts);
    $areaNow = $refused && is_string(old('areaId')) ? old('areaId') : '';
    $areaFault = $faults->fieldFor($form, 'areaId');
@endphp
<x-layouts.admin :title="ShowAcceptOffer::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowAcceptOffer::TITLE" id="acceptOffer" testid="acceptForm" save="Accept"
                  :back="route('admin.classDemand.offers')" :action="route('admin.classDemand.offers.acceptance', ['teachingOfferId' => $offer->id])"
                  :refusal="$doubleBooked ? null : $refusal" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\ClassDemand\AcceptOffer::form($offer->id), $offer->etag)">
        <x-slot:actions>
            @if ($doubleBooked)
                <button type="submit" class="btn btn-warning" name="{{ EventInput::DOUBLE_BOOKING }}" value="1" data-testid="acceptAnyway">Accept anyway</button>
            @endif
        </x-slot:actions>
        <x-slot:line>{{ $offer->course->name }}{{ $offer->person !== null ? ', '.$offer->person->name : '' }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($demand !== null)
            <p class="text-secondary mb-3" data-testid="acceptInterest">{{ ClassDemandWords::interest($demand) }}</p>
        @endif
        <div class="mb-3">
            <x-choices name="start" :id="$form.'-start'" label="Start" :choices="$starts" :value="$startNow" stacked />
            @if ($faults->fieldFor($form, 'startsAt') !== null && $startNow !== AcceptOffer::TYPED)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'startsAt') }}</div>
            @endif
        </div>
        <div data-mh-shown-when="start:{{ AcceptOffer::TYPED }}">
            @include('admin.shared.field', ['form' => $form, 'field' => 'startsAt', 'name' => 'startsAt', 'label' => 'Another start', 'type' => 'datetime-local'])
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'endsAt', 'name' => 'endsAt', 'label' => 'End', 'type' => 'datetime-local', 'required' => $length === null,
            'hint' => $length === null ? null : 'Left empty, '.CourseWords::length($length).' after the start.'])
        <div class="mb-3">
            <label class="form-label" for="{{ $form }}-areaId">Area</label>
            <select @class(['form-select', 'is-invalid' => $areaFault !== null]) id="{{ $form }}-areaId" name="areaId"
                    @if ($areaFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-areaId-error" @endif>
                <option value="">Not yet</option>
                @foreach ($areas instanceof ShownRefusal ? [] : $areas as $area)
                    <option value="{{ $area->id }}" @selected($areaNow === $area->id)>{{ $area->name }}</option>
                @endforeach
            </select>
            @if ($areaFault !== null)
                <div class="invalid-feedback" id="{{ $form }}-areaId-error">{{ $areaFault }}</div>
            @endif
            @if ($areas instanceof ShownRefusal)
                <x-refusal :refusal="$areas" />
            @endif
        </div>
        @include('admin.events.doubleBooking', ['refusal' => $refusal])
    </x-modal-page>
</x-layouts.admin>
