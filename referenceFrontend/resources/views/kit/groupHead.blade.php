{{--
    The head of a group's page (kit/groups/*.blade.php, kit/theme/*.blade.php): the group's title (App\Enums\KitGroup
    or ThemeGroup $group), the way back to the overview of Frontend components, and what the group holds.
--}}
<x-page-header :title="$group->title()" :back="route('kit.components')" back-label="Frontend components">
    {{ $group->line() }}
</x-page-header>
