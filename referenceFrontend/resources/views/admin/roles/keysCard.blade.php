{{--
    One card of the report of who may do what (App\Http\Controllers\Admin\Roles\ListGivenRoles): a page of
    keys as the API answered it, or the refusal of the read. $keys, $cardId, $title, $empty, $hint, and
    $cursorName, the query field of this list's own cursor; $pagedParts, where given, every paged part of
    the page, which its pager redraws together so the address describes the screen. On a phone each key is a block.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-card :title="$title" :id="$cardId.'Title'" :testid="$cardId" :part="$cardId.'List'" class="mb-3" flush>
    @if ($keys instanceof \App\Support\Api\ShownRefusal)
        <div class="card-body"><x-refusal :refusal="$keys" /></div>
    @else
        <div class="card-body pb-0"><p class="text-secondary">{{ $hint }}</p></div>
        @if ($keys->items === [])
            <x-empty>{{ $empty }}</x-empty>
        @else
            <x-table :label="$title" :headings="['Name', 'Last used', 'Expiration', 'Status']">
                @foreach ($keys->items as $key)
                    <tr>
                        <td><a href="{{ route('admin.keys.show', ['integrationKeyId' => $key->id]) }}">{{ $key->name }}</a></td>
                        <td>{{ $moments->show($key->lastUsedAt, 'Not used yet') }}</td>
                        <td>{{ $moments->show($key->expiresAt, 'No expiration') }}</td>
                        <td><x-feature::keys.key-state :key="$key" /></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-pager :target="$pagedParts ?? $cardId.'List'" :list="$keys" :cursor="$keys->nextCursor" :name="$cursorName" :label="'Pages of '.lcfirst($title)" :footer="true" />
    @endif
</x-card>
