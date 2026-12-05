<?php use Notebook\View; ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Notebook</title>
  <link rel="icon" type="image/svg+xml" href="<?= View::e(View::asset('/static/notes/favicon.svg')) ?>">
  <link rel="stylesheet" href="<?= View::e(View::asset('/static/notes/style.css')) ?>">
</head>
<body data-user-id="<?= (int) $userId ?>">
  <header id="toolbar">
    <button id="btn-sidebar" aria-label="Toggle sidebar" title="Toggle sidebar" aria-controls="sidebar" aria-expanded="true" aria-pressed="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/></svg></button>
    <button id="btn-save" aria-label="Save" title="Save (Ctrl/Cmd+S)" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"/><path d="M7 3v4a1 1 0 0 0 1 1h7"/></svg></button>
    <button id="btn-download" aria-label="Download" title="Download as Markdown" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/></svg></button>
    <button id="btn-new-note" aria-label="New note" title="New note"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M9 15h6"/><path d="M12 18v-6"/></svg></button>
    <button id="btn-new-folder" aria-label="New folder" title="New folder"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 10v6"/><path d="M9 13h6"/><path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/></svg></button>
    <button id="btn-rename" aria-label="Rename" title="Rename selected folder (F2)" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z"/><path d="m15 5 4 4"/></svg></button>
    <button id="btn-delete" aria-label="Delete" title="Delete selected item" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><path d="M10 11v6"/><path d="M14 11v6"/></svg></button>
    <span class="toolbar-separator" role="separator" aria-orientation="vertical"></span>
    <button id="btn-scroll-sync" aria-label="Sync scrolling" title="Sync scrolling" aria-pressed="true" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg></button>
    <span class="toolbar-separator" role="separator" aria-orientation="vertical"></span>
    <button id="btn-view-editor" aria-label="Editor only" title="Editor only" aria-pressed="false" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 8 5.5 12 9 16" transform="translate(3 0)"/><path d="m15 8 3.5 4-3.5 4" transform="translate(-3 0)"/></svg></button>
    <button id="btn-view-split" aria-label="Editor and preview" title="Editor and preview" aria-pressed="false" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M12 3v18"/></svg></button>
    <button id="btn-view-preview" aria-label="Preview only" title="Preview only" aria-pressed="false" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button>
    <span id="status"></span>
    <span class="spacer"></span>
    <span id="username"><?= View::e($username) ?></span>
    <form id="logout-form" method="post" action="/accounts/logout/">
      <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
      <button type="submit">Log out</button>
    </form>
  </header>
  <main>
    <aside id="sidebar" aria-label="Sidebar">
      <nav id="tree" aria-label="Notes" tabindex="-1"></nav>
      <div id="bin-divider" role="separator" aria-orientation="horizontal" aria-label="Resize bin" tabindex="0"></div>
      <section id="bin" aria-label="Bin">
        <div id="bin-header">
          <button id="bin-toggle" aria-expanded="true" aria-controls="bin-list"><span>Bin</span> (<span id="bin-count">0</span>)</button>
          <button id="btn-empty-bin" type="button" hidden>Empty bin</button>
        </div>
        <div id="bin-list"></div>
      </section>
    </aside>
    <div id="sidebar-divider" role="separator" aria-orientation="vertical" aria-label="Resize sidebar" tabindex="0"></div>
    <div id="sidebar-backdrop" hidden></div>
    <section id="editor" hidden>
      <div id="bin-banner" hidden><span>Deleted</span> <button id="btn-restore-open">Restore</button></div>
      <input id="title" type="text" placeholder="Title" aria-label="Title" autocomplete="off">
      <div id="panes">
        <div id="editor-host"></div>
        <div id="pane-divider" role="separator" aria-orientation="vertical" aria-label="Resize editor and preview" tabindex="0"></div>
        <div id="preview"></div>
      </div>
    </section>
    <section id="empty">Select a note or create a new one.</section>
  </main>
  <script src="<?= View::e(View::asset('/static/notes/vendor/marked.min.js')) ?>"></script>
  <script src="<?= View::e(View::asset('/static/notes/vendor/purify.min.js')) ?>"></script>
  <script src="<?= View::e(View::asset('/static/notes/vendor/codemirror.bundle.js')) ?>"></script>
  <script type="module" src="<?= View::e(View::asset('/static/notes/js/main.js')) ?>"></script>
</body>
</html>
