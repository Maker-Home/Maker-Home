{{--
    One row of a task list's "Channels it sends to" (admin.taskLists.settings, drawn by <x-repeater> as a
    table): the chat service, a choice of $transportNames, and the channel's name or id there, each in a
    cell of its own, and Remove ($remove) last. Where the person may not list plugins ($transports null)
    the chat service is drawn disabled, described by the kit's sentence, and sent as drawn, so a save
    keeps it. $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template of an empty
    row; $row its values (`pluginId`, `destination`); a fault the refusal names on the row is drawn on its
    channel.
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
