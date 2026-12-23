{{--
    One row of the channels a task list sends to (QUE-4): the chat service and the channel's name or id there,
    with Remove. Where the person may not list plugins the chat service is drawn disabled and sent as drawn,
    so a save keeps it; a fault the refusal names on the row is drawn on its channel.
--}}
@php
    $placeFault = $faults->fieldFor($form, 'posting.destinations.'.$place.'.destination') ?? $faults->fieldFor($form, 'posting.destinations.'.$place.'.pluginId');
@endphp
<tr data-testid="sharedPlace">
    <td>
        <x-field field="pluginId" :name="'destinations['.$place.'][pluginId]'" :id="'destination-'.$place.'-pluginId'" label="Chat service" type="select" width="medium" :no-permission="$transports === null" @class(['is-invalid' => $placeFault !== null]) testid="placePlugin">
            <option value="">None</option>
            @foreach ($transportNames as $pluginId => $name)
                <option value="{{ $pluginId }}" @selected($row['pluginId'] === $pluginId)>{{ $name }}</option>
            @endforeach
        </x-field>
        @if ($transports === null)
            <input type="hidden" name="destinations[{{ $place }}][pluginId]" value="{{ $row['pluginId'] }}">
        @endif
    </td>
    <td>
        <x-field field="destination" :name="'destinations['.$place.'][destination]'" :id="'destination-'.$place.'-destination'" label="Channel" width="medium" :value="$row['destination']" maxlength="200" autocomplete="off" :error="$placeFault" />
    </td>
    {{ $remove }}
</tr>
