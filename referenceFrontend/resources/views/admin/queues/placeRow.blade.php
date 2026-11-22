{{--
    One row of a queue's "Channels it sends to" (admin.queues.settings, drawn by <x-repeater>): the chat
    service, a choice of $transportNames, and the channel's name or id there. Where the person may not list
    plugins ($transports null) the chat service is drawn disabled, described by the kit's sentence, and sent
    as drawn, so a save keeps it. $place is the row's place, or App\Support\Kit\Repeater::PLACE in the
    template of an empty row; $row its values (`pluginId`, `place`); a fault the refusal names on the row
    is drawn on its channel.
--}}
@php
    $placeFault = $faults->fieldFor($form, 'posting.sharedPlaces.'.$place.'.place') ?? $faults->fieldFor($form, 'posting.sharedPlaces.'.$place.'.pluginId');
@endphp
<div class="row g-2" data-testid="sharedPlace">
    <div class="col-12 col-md-5">
        <label class="form-label" for="place-{{ $place }}-pluginId">Chat service</label>
        <select @class(['form-select', 'is-invalid' => $placeFault !== null]) id="place-{{ $place }}-pluginId" @if ($transports === null) disabled aria-describedby="transportsNoPermission" @else name="places[{{ $place }}][pluginId]" @endif data-testid="placePlugin">
            <option value="">None</option>
            @foreach ($transportNames as $pluginId => $name)
                <option value="{{ $pluginId }}" @selected($row['pluginId'] === $pluginId)>{{ $name }}</option>
            @endforeach
        </select>
        @if ($transports === null)
            <input type="hidden" name="places[{{ $place }}][pluginId]" value="{{ $row['pluginId'] }}">
        @endif
    </div>
    <div class="col-12 col-md-7">
        <label class="form-label" for="place-{{ $place }}-place">Channel</label>
        <input type="text" @class(['form-control', 'is-invalid' => $placeFault !== null]) id="place-{{ $place }}-place" name="places[{{ $place }}][place]" value="{{ $row['place'] }}" maxlength="200" autocomplete="off"
               @if ($placeFault !== null) aria-invalid="true" aria-describedby="place-{{ $place }}-error" @endif>
        @if ($placeFault !== null)
            <div class="invalid-feedback" id="place-{{ $place }}-error">{{ $placeFault }}</div>
        @endif
    </div>
</div>
