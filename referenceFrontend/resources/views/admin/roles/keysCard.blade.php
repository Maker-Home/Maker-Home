{{--
    One card of the report of who may do what (App\Http\Controllers\Admin\Roles\ListGivenRoles): a page of
    keys as the API answered it, or the refusal of the read. $keys, $cardId, $title, $empty, $hint, and
    $cursorName, the query field of this list's own cursor.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<section class="card mb-3" aria-labelledby="{{ $cardId }}Title" data-testid="{{ $cardId }}">
    <div class="card-header"><h2 class="card-title" id="{{ $cardId }}Title">{{ $title }}</h2></div>
    @if ($keys instanceof \App\Support\Api\ShownRefusal)
        <div class="card-body"><x-refusal :refusal="$keys" /></div>
    @else
        <div class="card-body pb-0"><p class="text-secondary">{{ $hint }}</p></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="{{ $title }}, which scroll sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr><th scope="col">Name</th><th scope="col">Last called</th><th scope="col">Ends</th><th scope="col">State</th></tr>
                </thead>
                <tbody>
                    @forelse ($keys->items as $key)
                        <tr>
                            <td><a href="{{ route('admin.keys.show', ['integrationKeyId' => $key->id]) }}">{{ $key->name }}</a></td>
                            <td>{{ $moments->show($key->lastCalledAt) }}</td>
                            <td>{{ $moments->show($key->endsAt, 'No end') }}</td>
                            <td><x-admin.key-state :key="$key" /></td>
                        </tr>
                    @empty
                        <tr><td colspan="4">{{ $empty }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-admin.pager :cursor="$keys->nextCursor" :name="$cursorName" :label="'Pages of '.lcfirst($title)" :footer="true" />
    @endif
</section>
