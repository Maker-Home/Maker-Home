{{--
    A form a plugin describes that no action opens, on its page (INT-6): its fields and its one action's
    Save (admin.plugins.sections.ownFormBody), sent in place and redrawing the plugin's sections, or sent as
    a page where it holds a secret.
--}}
<x-record-section :id="'pluginSection-'.$section->key" :title="$section->title ?? $section->form->action->label" card testid="pluginForm">
    @include('admin.plugins.sections.ownFormBody', ['ownPage' => false])
</x-record-section>
