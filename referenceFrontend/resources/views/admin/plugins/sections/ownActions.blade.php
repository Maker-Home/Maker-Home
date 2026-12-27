{{--
    A row of the actions a plugin offers on its page (INT-6), each drawn by admin.plugins.sections.ownAction.
--}}
<x-record-section :id="'pluginSection-'.$section->key" :title="$section->title ?? 'Actions'" card testid="pluginActions">
    <div class="btn-list">
        @foreach ($section->actions->actions as $action)
            @include('admin.plugins.sections.ownAction')
        @endforeach
    </div>
    @foreach ($section->actions->actions as $action)
        @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Plugins\InvokePluginAction::form($action->key), 'faults' => $formFaults])
    @endforeach
</x-record-section>
