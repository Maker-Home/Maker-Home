{{--
    The blocked addresses (App\Http\Controllers\Admin\Limits\ListBlockedAddresses), a page at a time, each
    with lifting it behind an "are you sure". Blocking one leads, in the page's header: a link to the form's
    own page (admin.limits.blockForm) that opens it in a modal over this page, and is that page with script
    off. Block an IP address and each Unblock are drawn disabled, with the kit's sentence, where the
    person may not make the call each makes. The block's save and each Unblock redraw the list in place. A
    refused Unblock is drawn in a line under its row ($faults), or by the page's notice where the row is no
    longer on the page (every-refusal). On a phone the table stacks.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-notices.from every-refusal />
<x-layouts.admin title="Blocked IP addresses">
    <x-page-header title="Blocked IP addresses">These IP addresses cannot reach the site.
        <x-slot:actions>
            <x-button :href="route('admin.limits.index')">Limits</x-button>
            <x-button variant="danger" :href="route('admin.limits.blockForm')" modal target="blockedList" testid="openBlockForm" operation="blockAddress">Block an IP address</x-button>
        </x-slot:actions>
    </x-page-header>
    <section id="blockedList" data-mh-part class="card" aria-labelledby="blockedTitle" data-testid="blockedAddresses">
        <div class="card-header"><h2 class="card-title" id="blockedTitle">Blocked now</h2></div>
        @if ($blocked->items === [])
            <div class="card-body"><x-empty testid="noBlocks">Nothing is blocked.</x-empty></div>
        @else
            <x-table label="The blocked IP addresses" :headings="['IP address or range', 'Reason', 'Blocked', 'Ends', 'Actions']" actions>
                @foreach ($blocked->items as $block)
                    <tr>
                        <td class="text-break"><code>{{ $block->range }}</code></td>
                        <td>{{ $block->reason }}</td>
                        <td>{{ $moments->show($block->createdAt) }}</td>
                        <td>{{ $block->endsAt === null ? 'Stays until an admin unblocks it' : $moments->show($block->endsAt) }}</td>
                        <td>
                            <x-permitted-action operation="unblockAddress" label="Unblock" :testid="'lift-'.$block->id" small>
                                <x-confirm-action :id="'lift-'.$block->id" :testid="'lift-'.$block->id" tone="primary" small :label="'Unblock'" :title="'Unblock '.$block->range.'?'" confirm="Unblock" :action="route('admin.limits.unblock', ['blockedAddressId' => $block->id])" method="delete" target="blockedList">
                                    <p class="mb-0">It can reach the site again. The usual limits still apply.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </td>
                    </tr>
                    @if ($faults->refusalFor(\App\Http\Controllers\Admin\Limits\ListBlockedAddresses::unblockForm($block->id)) !== null)
                        <tr data-testid="unblockRefused">
                            <td colspan="5" data-label="Unblock">@include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Limits\ListBlockedAddresses::unblockForm($block->id)])</td>
                        </tr>
                    @endif
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="blockedList" :list="$blocked" :cursor="$blocked->nextCursor" label="Pages of the blocked IP addresses" footer />
    </section>
</x-layouts.admin>
