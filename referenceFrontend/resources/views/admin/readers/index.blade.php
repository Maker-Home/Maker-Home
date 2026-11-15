{{--
    The readers (App\Http\Controllers\Admin\Readers\ListReaders): the working keys given the access check,
    each with its name, which leads to its key's page; when it last called, in plain words, and marked
    where it has gone quiet against how often it is expected to call ($now is the moment seen from); what
    the program behind it last said of itself; what it is told to show while it waits; and the
    demonstration it is in, with its title where the reference reader knows the name and when it ends.
    A reader in a demonstration is marked, with a sentence that it lets nobody in until it ends. Where
    $mayManage says the API lets the person manage keys, each row offers to start a demonstration, which
    opens its form in a modal, and to end one, an "are you sure" box. $more says keys were left unread.
    On a phone the table's rows stack. The form's page loads formFits.js; this page loads it too, for the
    form a modal shows here.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Support\Admin\HowLongAgo')
@use('App\Support\Admin\ReaderDemonstrations')
<x-layouts.admin title="Readers">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Readers">
        A reader is a door or machine reader that checks people's codes. Each one uses an integration key that is allowed to check access.
    </x-page-header>
    <x-admin.flash />
    <x-card title="Readers" id="readersTitle" flush testid="readers">
        @if ($readers === [])
            <x-empty testid="noReaders">
                No reader is set up yet. A reader needs a working integration key that is allowed to check access.
                <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.keys.index') }}">Integration keys</a></x-slot:action>
            </x-empty>
        @else
            <x-table label="Readers" :headings="['Reader', 'Last checked in', 'Says it is', 'Shows', 'Demonstration']" :actions="$mayManage">
                @foreach ($readers as $reader)
                    <tr data-testid="reader">
                        <td><a href="{{ route('admin.keys.show', ['integrationKeyId' => $reader->id]) }}">{{ $reader->name }}</a></td>
                        <td data-testid="readerLastCalled">
                            @if ($reader->lastCalledAt === null)
                                Never
                            @else
                                <time datetime="{{ \DateTimeImmutable::createFromInterface($reader->lastCalledAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') }}" title="{{ $moments->show($reader->lastCalledAt) }}">{{ HowLongAgo::of($reader->lastCalledAt, $now) }}</time>
                            @endif
                            @if ($reader->quiet)
                                <span class="badge bg-warning-lt" data-testid="readerOverdue">Overdue</span>
                            @endif
                        </td>
                        <td data-testid="readerSaysItIs">{{ $reader->clientName === null ? 'Nothing yet' : trim($reader->clientName.' '.($reader->clientVersion ?? '')) }}</td>
                        <td data-testid="readerShows">{{ $reader->screen->layout === '' ? 'Its own words' : $reader->screen->layout }}</td>
                        <td data-testid="readerDemonstration">
                            @if ($reader->demonstration === null)
                                None
                            @else
                                <span class="badge bg-danger-lt" data-testid="readerInDemonstration">In a demonstration</span>
                                {{ ReaderDemonstrations::titleOf($reader->demonstration->name) }}, until {{ $moments->show($reader->demonstration->endsAt) }}.
                                <div class="form-hint">It lets nobody in until the demonstration ends.</div>
                            @endif
                        </td>
                        @if ($mayManage)
                            <td>
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.readers.demonstration', ['integrationKeyId' => $reader->id]) }}" data-mh-modal data-testid="startDemonstration">{{ $reader->demonstration === null ? 'Start a demonstration' : 'Change the demonstration' }}</a>
                                @if ($reader->demonstration !== null)
                                    <x-confirm-action :id="'endDemonstration'.$loop->index" testid="endDemonstration" label="End the demonstration" :title="'End the demonstration on '.$reader->name.'?'" confirm="End it" method="delete" tone="primary" small
                                                      :action="route('admin.readers.endDemonstration', ['integrationKeyId' => $reader->id])">
                                        <p class="mb-0">The reader goes back to checking codes and letting people in as usual.</p>
                                    </x-confirm-action>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
            @if ($more)
                <div class="card-footer"><p class="form-hint mb-0" data-testid="readersMore">There are more keys than this page reads, so some readers may be missing. The integration keys page lists every key.</p></div>
            @endif
        @endif
    </x-card>
</x-layouts.admin>
