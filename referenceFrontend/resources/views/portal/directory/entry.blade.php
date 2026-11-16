{{--
    One person's entry in the member directory (App\Http\Controllers\Portal\Directory\ShowDirectoryEntry):
    their name, their photo where they chose to show it ($photo, a data: address the page's policy
    allows), their email address where they chose to show it, and each value of the organization's fields
    they chose to show. Nothing else of them.
--}}
<x-layouts.portal :title="$entry->name" width="reading">
    <x-page-header :title="$entry->name" :back="$back" back-label="Directory" />
    <x-card title="What they show" id="entryTitle" testid="directoryEntry">
        @if ($photo !== null)
            <img class="img-fluid rounded mb-3" src="{{ $photo }}" alt="Photo of {{ $entry->name }}" data-testid="directoryPhoto">
        @endif
        <dl class="row mb-0">
            <dt class="col-12 col-sm-5">Email</dt>
            <dd class="col-12 col-sm-7" data-testid="entryEmail">
                @if ($entry->email !== null)
                    <a href="mailto:{{ $entry->email }}">{{ $entry->email }}</a>
                @else
                    Not shown
                @endif
            </dd>
            @foreach ($entry->fields as $field)
                <dt class="col-12 col-sm-5">{{ $field->name }}</dt>
                <dd class="col-12 col-sm-7" data-testid="entryField">{{ $field->value }}</dd>
            @endforeach
        </dl>
    </x-card>
</x-layouts.portal>
