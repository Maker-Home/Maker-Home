{{--
    The head of a group's page (kit/groups/*.blade.php, kit/theme/*.blade.php): the group's title (App\Enums\KitGroup or ThemeGroup
    $group), the way back to the overview in the same face ($face, App\Support\Admin\Face), what the group
    holds, the links to the group's page in the other layouts, and under the head the row of the groups,
    the ones shown marked (<x-kit.groups>).
--}}
@php($linkFace = $face === \App\Support\Admin\Face::Public ? null : $face->value)
<x-page-header :title="$group->title()" :back="route('kit.components', $linkFace === null ? [] : ['face' => $linkFace])" back-label="Frontend components">
    {{ $group->line() }}
    <x-slot:actions>
        @include('kit.layouts', ['shown' => $face->value, 'group' => $group])
    </x-slot:actions>
</x-page-header>
<x-kit.groups :face="$linkFace" :shown="$group" />
