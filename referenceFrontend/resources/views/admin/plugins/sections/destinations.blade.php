{{--
    A message transport's section of its plugin's page (App\Http\Controllers\Admin\Plugins\ShowPlugin,
    docs/design.md INT-6, MSG-12, SLK-1): the card Channels, the channels a post may go to as
    `listDestinations` answers them ($destinations), under the one line that says how a private channel is
    added, in the plugin's own name. A table of each channel's name, whether it is private, and how many
    characters a pin there holds; on a phone the table stacks. Where the transport holds more than it lists,
    a line says the list shows the first 2,000. Where the transport cannot be asked, the refusal's words stand
    in place of the rows. For a person who may not list them, the kit's sentence stands in their place and
    nothing is read.
--}}
@use('App\Support\Admin\SystemWords')
@use('App\Support\Kit\NoPermission')
<x-record-section id="pluginDestinations" title="Channels" card flush testid="sectionDestinations">
    @if (! $destinations['shown'])
        <x-empty testid="destinationsNoPermission">{{ NoPermission::WORDS }}</x-empty>
    @else
        <div class="card-body pb-2">
            <p class="form-hint mb-0" data-testid="destinationsPrivateHint">To post to a private channel, invite the app to it in {{ $plugin->name }}.</p>
            @if ($destinations['more'])
                <p class="form-hint mb-0 mt-2" data-testid="destinationsMore">Showing the first 2,000 channels.</p>
            @endif
        </div>
        @if ($destinations['refused'] !== null)
            <div class="card-body"><x-refusal :refusal="$destinations['refused']" /></div>
        @elseif ($destinations['rows'] === [])
            <x-empty testid="noDestinations">No channels yet.</x-empty>
        @else
            <x-table label="The channels" :headings="['Name', 'Private', 'Pin holds']" data-testid="destinations">
                @foreach ($destinations['rows'] as $destination)
                    <tr data-testid="destination">
                        <td>{{ $destination->name }}</td>
                        <td>{{ $destination->private ? 'Yes' : 'No' }}</td>
                        <td>{{ $destination->pinMaxLength === null ? '' : SystemWords::count($destination->pinMaxLength, 'character', 'characters') }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    @endif
</x-record-section>
