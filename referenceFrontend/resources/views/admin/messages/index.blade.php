{{--
    The Messages page under Communications: every message sent to a person, newest first, a page at a time under
    the list's bar (MSG-8, W-142). $messages is a page of the API's list and $cursor the page's cursor; $bar the
    list's bar, with the search of the recipient, Source, Channel, Status and When, a Person pill and the
    built-in views. The bar and the list redraw in place and the address follows; with nothing in the list it
    says so.
--}}
@use('App\Http\Controllers\Admin\Messages\ListMessages')
<x-layouts.admin :title="ListMessages::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListMessages::TITLE">
        Every message sent to a person, as it was sent: notices of the system, messages from instructors, students and admins, and broadcasts.
    </x-page-header>

    <x-list-bar :bar="$bar" label="Messages" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Messages" id="messagesTitle" part="messagesListed" flush testid="messagesListed">
            @if ($messages->items === [])
                <x-empty testid="noMessages">{{ $filtered ? 'No message matches these filters.' : 'No message sent yet.' }}</x-empty>
            @else
                <x-table label="Messages" :headings="['From', 'To', 'Message', 'Channel', 'Sent', 'Status']">
                    @foreach ($messages->items as $message)
                        @include('admin.messages.row', ['message' => $message, 'withRecipient' => true])
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$messages" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.messages.index', $kept) : null"
                           :previous="$messages->previousCursor !== null ? route('admin.messages.index', [...$kept, 'cursor' => $messages->previousCursor]) : null"
                           :next="$messages->nextCursor !== null ? route('admin.messages.index', [...$kept, 'cursor' => $messages->nextCursor]) : null" label="Pages of the messages" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
