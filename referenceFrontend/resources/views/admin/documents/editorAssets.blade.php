{{--
    The editor of a document's text (public/assets/documentEditor.js, over the committed editor under
    public/assets/vendor/stacks-editor/) with its two stylesheets, for the scripts slot of each page that
    writes a document's text (admin.documents.textFields) or a program's or a session's description:
    a program's page, a session's page and an instructor's Edit the class, with the teaching card and the
    Teaching page, which open Edit the class in the modal; and the setting About teaching's page, which is
    Markdown as a description is (admin.settings.show). No other page loads it.
--}}
<link rel="stylesheet" href="/assets/vendor/stacks-editor/styles.css?v={{ (int) filemtime(public_path('assets/vendor/stacks-editor/styles.css')) }}">
<link rel="stylesheet" href="/assets/documentEditor.css?v={{ (int) filemtime(public_path('assets/documentEditor.css')) }}">
<script src="/assets/vendor/stacks-editor/app.bundle.js?v={{ (int) filemtime(public_path('assets/vendor/stacks-editor/app.bundle.js')) }}" defer></script>
<script src="/assets/documentEditor.js?v={{ (int) filemtime(public_path('assets/documentEditor.js')) }}" defer></script>
