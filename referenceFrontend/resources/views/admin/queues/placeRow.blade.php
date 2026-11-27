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
        <x-field field="pluginId" :name="'places['.$place.'][pluginId]'" :id="'place-'.$place.'-pluginId'" label="Chat service" type="select" :no-permission="$transports === null" @class(['is-invalid' => $placeFault !== null]) testid="placePlugin">
            <option value="">None</option>
            @foreach ($transportNames as $pluginId => $name)
                <option value="{{ $pluginId }}" @selected($row['pluginId'] === $pluginId)>{{ $name }}</option>
            @endforeach
        </x-field>
        @if ($transports === null)
            <input type="hidden" name="places[{{ $place }}][pluginId]" value="{{ $row['pluginId'] }}">
        @endif
    </div>
    <div class="col-12 col-md-7">
        <x-field field="place" :name="'places['.$place.'][place]'" :id="'place-'.$place.'-place'" label="Channel" :value="$row['place']" maxlength="200" autocomplete="off" :error="$placeFault" />
    </div>
</div>
