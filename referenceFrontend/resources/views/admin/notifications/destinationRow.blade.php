{{--
    One row of a notification's chat channels (admin.notifications.show, drawn by <x-repeater> as a
    table): the chat service, a choice of $transports by name, or its plugin's id typed where they cannot
    be listed ($transports null), and the channel, each in a cell of its own, and Remove ($remove) last.
    $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template of an empty row; $row
    its values (`pluginId`, `destination`); a fault the refusal names on the row's fields ($refusal) is
    drawn on that field.
--}}
@php
    $pluginField = 'destinations.'.$place.'.pluginId';
    $destinationField = 'destinations.'.$place.'.destination';
    $chosen = $row['pluginId'];
@endphp
<tr data-testid="sharedPlace">
    <td>
        @if ($transports !== null)
            <x-field :field="$pluginField" :name="'destinations['.$place.'][pluginId]'" :id="'placePlugin'.$place" label="Chat service" type="select" width="medium" :error="$refusal?->fields[$pluginField] ?? null">
                <option value="">None</option>
                @foreach ($transports as $transport)
                    <option value="{{ $transport->id }}" @selected($chosen === $transport->id)>{{ $transport->name }}</option>
                @endforeach
                @if ($chosen !== '' && ! in_array($chosen, array_map(static fn (\App\ApiClient\Plugin $transport): string => $transport->id, $transports), true))
                    <option value="{{ $chosen }}" selected>A chat service this page cannot name</option>
                @endif
            </x-field>
        @else
            <x-field :field="$pluginField" :name="'destinations['.$place.'][pluginId]'" :id="'placePlugin'.$place" label="Chat service" width="medium" :value="$chosen" hint="The chat plugin's id, from its page under Plugins." autocomplete="off" :error="$refusal?->fields[$pluginField] ?? null" />
        @endif
    </td>
    <td>
        <x-field :field="$destinationField" :name="'destinations['.$place.'][destination]'" :id="'placeName'.$place" label="Channel" width="medium" :value="$row['destination']" autocomplete="off" :error="$refusal?->fields[$destinationField] ?? null" />
    </td>
    {{ $remove }}
</tr>
