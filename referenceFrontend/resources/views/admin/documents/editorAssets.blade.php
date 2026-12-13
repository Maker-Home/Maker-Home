{{--
    The editor of a document's text (public/assets/documentEditor.js, over the committed editor under
    public/assets/vendor/stacks-editor/) with its two stylesheets, for the scripts slot of each page that
    writes a document's text (admin.documents.textFields) or a course's or a general event's description:
    a course's page, an event's page and an instructor's Edit the course, with the teaching card and the
    page of classes, which open Edit the course in the modal. No other page loads it.
--}}
<link rel="stylesheet" href="/assets/vendor/stacks-editor/styles.css?v={{ (int) filemtime(public_path('assets/vendor/stacks-editor/styles.css')) }}">
<link rel="stylesheet" href="/assets/documentEditor.css?v={{ (int) filemtime(public_path('assets/documentEditor.css')) }}">
<script src="/assets/vendor/stacks-editor/app.bundle.js?v={{ (int) filemtime(public_path('assets/vendor/stacks-editor/app.bundle.js')) }}" defer></script>
<script src="/assets/documentEditor.js?v={{ (int) filemtime(public_path('assets/documentEditor.js')) }}" defer></script>
