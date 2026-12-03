"""Playwright UI tests for the PHP notebook app.

Same behaviour as the original Django suite (notes/test_ui.py). The Django ORM is replaced
by db.py and the Django live server by a `php -S` process (see base.py).
"""

import json
import uuid

from base import MOD, UITestCase
from db import Folder, Note, User


class AuthUITests(UITestCase):
    def test_anonymous_user_is_sent_to_login(self):
        self.page.goto(self.live_server_url + '/')
        self.assertIn('/accounts/login/', self.page.url)

    def test_login_shows_notebook(self):
        self.open_app()
        self.assertEqual(self.page.url, self.live_server_url + '/')
        self.assertTrue(self.page.locator('#btn-save').is_visible())
        self.assertEqual(self.page.locator('#username').inner_text(), 'alice')

    def test_empty_notebook_shows_hint(self):
        self.open_app()
        self.assertTrue(self.page.locator('#empty').is_visible())
        self.assertTrue(self.page.locator('#editor').is_hidden())
        self.assertTrue(self.page.locator('#btn-save').is_disabled())

    def test_tree_shows_only_own_notes(self):
        Note.objects.create(owner=self.user, title='Mine')
        bob = User.objects.create_user('bob', password='pw')
        Note.objects.create(owner=bob, title='Bobs')
        self.open_app()
        self.row('Mine').wait_for()
        self.assertEqual(self.row('Mine').count(), 1)
        self.assertEqual(self.row('Bobs').count(), 0)


class FolderDoubleClickUITests(UITestCase):
    # Real mouse events: two clicks in quick succession, like a user double-clicking.
    def double_click_name(self, text):
        box = self.row(text).locator('.label').bounding_box()
        self.page.mouse.click(
            box['x'] + box['width'] / 2,
            box['y'] + box['height'] / 2,
            click_count=2,
            delay=80,
        )

    def is_selected(self, text):
        return 'selected' in self.row(text).get_attribute('class').split()

    def test_double_click_folder_name_toggles_once_and_selects(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.assertEqual(self.row('Inside').count(), 0)

        self.double_click_name('F')
        self.row('Inside').wait_for()
        self.page.wait_for_timeout(300)
        self.assertEqual(self.row('Inside').count(), 1)
        self.assertTrue(self.is_selected('F'))

        self.double_click_name('F')
        self.page.wait_for_function('document.querySelectorAll("#tree .row").length === 1')
        self.page.wait_for_timeout(300)
        self.assertEqual(self.row('Inside').count(), 0)
        self.assertTrue(self.is_selected('F'))


class FolderDoubleClickFirefoxUITests(FolderDoubleClickUITests):
    browser_name = 'firefox'


class EditorUITests(UITestCase):
    def test_new_note_is_created_on_server_and_opened(self):
        self.open_app()
        self.page.click('#btn-new-note')
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(self.page.input_value('#title'), 'Untitled')
        self.assertEqual(Note.objects.count(), 1)
        self.assertEqual(self.row('Untitled').count(), 1)

    def test_open_note_from_tree(self):
        Note.objects.create(owner=self.user, title='Hello', body='# Heading\n\ntext')
        self.open_app()
        self.row('Hello').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(self.page.input_value('#title'), 'Hello')
        self.assertEqual(self.body_text(), '# Heading\n\ntext')
        self.assertEqual(self.page.locator('#preview h1').inner_text(), 'Heading')

    def test_live_preview_updates_while_typing(self):
        Note.objects.create(owner=self.user, title='N')
        self.open_app()
        self.row('N').click()
        self.page.fill('#body', '**bold** text')
        self.assertEqual(self.page.locator('#preview strong').inner_text(), 'bold')

    def test_preview_sanitizes_html(self):
        Note.objects.create(owner=self.user, title='N')
        self.open_app()
        self.page.evaluate('window.xss = false')
        self.row('N').click()
        self.page.fill(
            '#body',
            '<img src=x onerror="window.xss=true"><script>window.xss=true</script>'
            '<a href="javascript:window.xss=true">link</a>',
        )
        self.page.wait_for_timeout(300)
        self.assertFalse(self.page.evaluate('window.xss'))
        self.assertEqual(self.page.locator('#preview script').count(), 0)
        self.assertEqual(self.page.locator('#preview [onerror]').count(), 0)
        href = self.page.locator('#preview a').first.get_attribute('href')
        self.assertFalse(href and href.startswith('javascript:'))

    def test_tree_does_not_render_html_in_titles(self):
        Note.objects.create(owner=self.user, title='<b>bold</b>')
        self.open_app()
        self.assertEqual(self.page.locator('#tree b').count(), 0)
        self.assertEqual(self.row('<b>bold</b>').count(), 1)

    def test_save_button_enabled_only_when_dirty_and_saves_title_and_body(self):
        note = Note.objects.create(owner=self.user, title='Old', body='old')
        self.open_app()
        self.row('Old').click()
        self.assertTrue(self.page.locator('#btn-save').is_disabled())
        self.page.fill('#title', 'New title')
        self.page.fill('#body', 'new body')
        self.assertTrue(self.page.locator('#btn-save').is_enabled())
        self.page.click('#btn-save')
        self.page.wait_for_function("document.getElementById('btn-save').disabled")
        note.refresh_from_db()
        self.assertEqual((note.title, note.body), ('New title', 'new body'))
        self.assertEqual(self.status(), 'Saved')
        self.assertEqual(self.row('New title').count(), 1)
        self.assertEqual(self.draft_keys(), [])

    def test_ctrl_s_saves(self):
        note = Note.objects.create(owner=self.user, title='T', body='')
        self.open_app()
        self.row('T').click()
        self.page.fill('#body', 'via shortcut')
        self.page.locator('#body').press('Control+s')
        self.page.wait_for_function("document.getElementById('btn-save').disabled")
        note.refresh_from_db()
        self.assertEqual(note.body, 'via shortcut')

    def test_blank_title_saved_as_untitled(self):
        note = Note.objects.create(owner=self.user, title='T')
        self.open_app()
        self.row('T').click()
        self.page.fill('#title', '   ')
        self.page.click('#btn-save')
        self.page.wait_for_function("document.getElementById('title').value === 'Untitled'")
        note.refresh_from_db()
        self.assertEqual(note.title, 'Untitled')


class CodeMirrorEditorUITests(UITestCase):
    LINE_COLOR_JS = """(text) => {
        const line = [...document.querySelectorAll('#body .cm-line')]
            .find(l => l.innerText.includes(text));
        if (!line) return null;
        const span = line.querySelector('span');
        return getComputedStyle(span || line).color;
    }"""

    def open_note(self, body):
        Note.objects.create(owner=self.user, title='N', body=body)
        self.open_app()
        self.row('N').click()
        self.page.wait_for_selector('#editor-host .cm-editor')
        self.page.wait_for_selector('#body .cm-line')

    def test_editor_is_codemirror_not_textarea(self):
        self.open_note('text')
        self.assertEqual(self.page.locator('textarea#body').count(), 0)
        self.assertEqual(self.page.locator('#editor-host .cm-editor').count(), 1)
        self.assertEqual(self.page.locator('#body').get_attribute('contenteditable'), 'true')

    def test_markdown_heading_and_python_fence_are_highlighted(self):
        self.open_note('# Title\n\nplain text\n\n```python\ndef greet(): return 1\n```')
        plain = self.page.evaluate(self.LINE_COLOR_JS, 'plain text')
        heading = self.page.evaluate(self.LINE_COLOR_JS, 'Title')
        self.assertGreaterEqual(self.page.locator('#body .cm-line span').count(), 1)
        self.assertNotEqual(heading, plain)
        python_js = """() => [...document.querySelectorAll('#body .cm-line')]
                .filter(l => l.innerText.includes('def greet'))
                .flatMap(l => [...l.querySelectorAll('span')])
                .map(s => getComputedStyle(s).color)"""
        self.page.wait_for_function(f'({python_js})().length > 0')
        python_colors = self.page.evaluate(python_js)
        self.assertTrue(python_colors, 'python line has no highlighted span')
        self.assertTrue(any(c != plain for c in python_colors), python_colors)

    def test_alt_arrow_up_moves_line_up(self):
        self.open_note('one\ntwo\nthree')
        self.page.locator('#body .cm-line', has_text='two').click()
        self.page.keyboard.press('Alt+ArrowUp')
        self.assertEqual(self.body_text(), 'two\none\nthree')
        self.page.wait_for_selector('#tree .dot')
        self.assertTrue(self.page.locator('#btn-save').is_enabled())

    def test_alt_arrow_down_moves_line_down(self):
        self.open_note('one\ntwo\nthree')
        self.page.locator('#body .cm-line', has_text='one').click()
        self.page.keyboard.press('Alt+ArrowDown')
        self.assertEqual(self.body_text(), 'two\none\nthree')
        self.page.wait_for_selector('#tree .dot')
        self.assertTrue(self.page.locator('#btn-save').is_enabled())

    def test_shift_alt_arrow_down_copies_line_down(self):
        self.open_note('one\ntwo\nthree')
        self.page.locator('#body .cm-line', has_text='two').click()
        self.page.keyboard.press('Shift+Alt+ArrowDown')
        self.assertEqual(self.body_text(), 'one\ntwo\ntwo\nthree')
        self.page.wait_for_selector('#tree .dot')

    def test_shift_alt_arrow_up_copies_line_up(self):
        self.open_note('one\ntwo\nthree')
        self.page.locator('#body .cm-line', has_text='three').click()
        self.page.keyboard.press('Shift+Alt+ArrowUp')
        self.assertEqual(self.body_text(), 'one\ntwo\nthree\nthree')
        self.page.wait_for_selector('#tree .dot')

    def test_typing_in_editor_updates_preview(self):
        self.open_note('')
        self.page.click('#body')
        self.page.keyboard.type('## Live')
        self.page.wait_for_function(
            "[...document.querySelectorAll('#preview h2')].some(h => h.innerText === 'Live')"
        )
        self.assertEqual(self.page.locator('#preview h2').inner_text(), 'Live')

    def test_ctrl_s_saves_typed_editor_content(self):
        note = Note.objects.create(owner=self.user, title='N', body='')
        self.open_app()
        self.row('N').click()
        self.page.wait_for_selector('#body .cm-line')
        self.page.click('#body')
        self.page.keyboard.type('saved from editor')
        self.page.keyboard.press('Control+s')
        self.page.wait_for_function("document.getElementById('btn-save').disabled")
        note.refresh_from_db()
        self.assertEqual(note.body, 'saved from editor')


class TreeUITests(UITestCase):
    def test_new_folder_and_note_inside_selected_folder(self):
        self.open_app()
        self.prompt_answer = 'Projects'
        self.page.click('#btn-new-folder')
        self.row('Projects').wait_for()
        folder = Folder.objects.get(name='Projects')
        self.assertIsNone(folder.parent)

        self.page.click('#btn-new-note')
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(Note.objects.get().folder, folder)

    def test_new_note_with_note_selected_goes_to_its_folder(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Existing', folder=folder)
        self.open_app()
        self.row('F').locator('.icon-chevron').click()
        self.row('Existing').click()
        self.page.click('#btn-new-note')
        self.page.wait_for_function('document.querySelectorAll("#tree .row").length === 3')
        self.assertEqual(Note.objects.filter(folder=folder).count(), 2)

    def test_new_note_without_selection_goes_to_root(self):
        self.open_app()
        self.page.click('#btn-new-note')
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertIsNone(Note.objects.get().folder)

    def test_nested_folders_via_ui(self):
        self.open_app()
        self.prompt_answer = 'Outer'
        self.page.click('#btn-new-folder')
        self.row('Outer').wait_for()
        self.prompt_answer = 'Inner'
        self.page.click('#btn-new-folder')
        self.row('Inner').wait_for()
        self.assertEqual(Folder.objects.get(name='Inner').parent.name, 'Outer')

    def is_selected(self, text):
        return 'selected' in self.row(text).get_attribute('class').split()

    def test_folder_expand_and_collapse(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.assertEqual(self.row('Inside').count(), 0)
        self.row('F').locator('.icon-chevron').click()
        self.assertEqual(self.row('Inside').count(), 1)
        self.row('F').locator('.icon-chevron').click()
        self.assertEqual(self.row('Inside').count(), 0)

    def test_click_name_on_collapsed_folder_selects_and_keeps_collapsed(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.row('F').locator('.label').click()
        self.page.wait_for_function('document.querySelector("#tree .row.selected") !== null')
        self.assertTrue(self.is_selected('F'))
        self.assertEqual(self.row('Inside').count(), 0)

    def test_click_name_on_expanded_folder_selects_and_keeps_expanded(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.row('F').locator('.icon-chevron').click()
        self.assertEqual(self.row('Inside').count(), 1)
        self.row('Inside').wait_for()
        self.row('F').locator('.label').click()
        self.page.wait_for_function('document.querySelector("#tree .row.selected") !== null')
        self.assertTrue(self.is_selected('F'))
        self.assertEqual(self.row('Inside').count(), 1)

    def test_click_chevron_toggles_without_needing_selection(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.row('F').locator('.icon-chevron').click()
        self.row('Inside').wait_for()
        self.assertEqual(self.row('Inside').count(), 1)
        self.row('F').locator('.icon-chevron').click()
        self.page.wait_for_function('document.querySelectorAll("#tree .row").length === 1')
        self.assertEqual(self.row('Inside').count(), 0)

    def test_double_click_folder_row_toggles_exactly_once(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.row('F').dblclick()
        self.row('Inside').wait_for()
        self.assertEqual(self.row('Inside').count(), 1)
        self.assertTrue(self.is_selected('F'))
        self.row('F').dblclick()
        self.page.wait_for_function('document.querySelectorAll("#tree .row").length === 1')
        self.assertEqual(self.row('Inside').count(), 0)

    def test_creating_note_in_collapsed_selected_folder_expands_it(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.row('F').locator('.label').click()
        self.assertEqual(self.row('Inside').count(), 0)
        self.page.click('#btn-new-note')
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(self.row('Inside').count(), 1)
        self.assertEqual(Note.objects.filter(folder=folder).count(), 2)

    def test_rename_folder(self):
        folder = Folder.objects.create(owner=self.user, name='Old')
        self.open_app()
        self.row('Old').click()
        self.prompt_answer = 'Renamed'
        self.page.click('#btn-rename')
        self.row('Renamed').wait_for()
        folder.refresh_from_db()
        self.assertEqual(folder.name, 'Renamed')

    def test_rename_disabled_for_note_selection_and_nothing_selected(self):
        Note.objects.create(owner=self.user, title='N')
        self.open_app()
        self.assertTrue(self.page.locator('#btn-rename').is_disabled())
        self.assertTrue(self.page.locator('#btn-delete').is_disabled())
        self.row('N').click()
        self.assertTrue(self.page.locator('#btn-rename').is_disabled())
        self.assertTrue(self.page.locator('#btn-delete').is_enabled())

    def test_delete_note_with_confirmation(self):
        Note.objects.create(owner=self.user, title='Doomed')
        self.open_app()
        self.row('Doomed').click()
        self.page.click('#btn-delete')
        self.page.wait_for_selector('#editor[hidden]', state='attached')
        self.assertEqual(Note.objects.count(), 0)
        self.assertEqual(self.row('Doomed').count(), 0)
        self.assertIn('Doomed', self.dialogs[-1][1])

    def test_cancelled_delete_keeps_note(self):
        Note.objects.create(owner=self.user, title='Safe')
        self.open_app()
        self.row('Safe').click()
        self.dialog_accept = False
        self.page.click('#btn-delete')
        self.page.wait_for_timeout(300)
        self.assertEqual(Note.objects.count(), 1)
        self.assertEqual(self.row('Safe').count(), 1)

    def test_delete_folder_cascades_and_confirmation_shows_counts(self):
        outer = Folder.objects.create(owner=self.user, name='Outer')
        inner = Folder.objects.create(owner=self.user, name='Inner', parent=outer)
        Note.objects.create(owner=self.user, title='A', folder=outer)
        Note.objects.create(owner=self.user, title='B', folder=inner)
        Note.objects.create(owner=self.user, title='Keep')
        self.open_app()
        self.row('Outer').click()
        self.page.click('#btn-delete')
        self.page.wait_for_function('document.querySelectorAll("#tree .row").length === 1')
        message = self.dialogs[-1][1]
        self.assertIn('2 note(s)', message)
        self.assertIn('1 subfolder(s)', message)
        self.assertEqual(Folder.objects.count(), 0)
        self.assertEqual(list(Note.objects.values_list('title', flat=True)), ['Keep'])

    def test_deleting_folder_closes_open_note_inside(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.row('F').locator('.icon-chevron').click()
        self.row('Inside').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.row('F').locator('.label').click()
        self.page.click('#btn-delete')
        self.page.wait_for_selector('#editor[hidden]', state='attached')
        self.assertEqual(Note.objects.count(), 0)


class DraftUITests(UITestCase):
    def test_edits_are_autosaved_to_browser_not_server(self):
        note = Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        self.row('T').click()
        self.page.fill('#body', 'local edit')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        key = self.draft_keys()[0]
        self.assertIn(f':{self.user.pk}:', key)
        self.assertIn(str(note.id), key)
        note.refresh_from_db()
        self.assertEqual(note.body, 'server')

    def test_dirty_dot_shown_in_tree(self):
        Note.objects.create(owner=self.user, title='T')
        self.open_app()
        self.row('T').click()
        self.assertEqual(self.page.locator('#tree .dot').count(), 0)
        self.page.fill('#body', 'x')
        self.page.wait_for_selector('#tree .dot')

    def test_dot_clears_when_body_is_reverted_to_saved(self):
        Note.objects.create(owner=self.user, title='T', body='')
        self.open_app()
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#body', 'typed then removed')
        self.page.wait_for_selector('#tree .dot')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.assertTrue(self.page.locator('#btn-save').is_enabled())
        self.page.fill('#body', '')
        self.page.wait_for_function(
            "!document.querySelector('#tree .dot')", timeout=1500
        )
        self.assertTrue(self.page.locator('#btn-save').is_disabled())
        self.page.wait_for_function(
            "Object.keys(localStorage).filter(k => k.startsWith('notebook:')).length === 0",
            timeout=1500,
        )
        self.assertEqual(self.draft_keys(), [])

    def test_dot_clears_when_title_is_reverted_to_saved(self):
        Note.objects.create(owner=self.user, title='T', body='')
        self.open_app()
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#title', 'changed')
        self.page.wait_for_selector('#tree .dot')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.assertTrue(self.page.locator('#btn-save').is_enabled())
        self.page.fill('#title', 'T')
        self.page.wait_for_function(
            "!document.querySelector('#tree .dot')", timeout=1500
        )
        self.assertTrue(self.page.locator('#btn-save').is_disabled())
        self.page.wait_for_function(
            "Object.keys(localStorage).filter(k => k.startsWith('notebook:')).length === 0",
            timeout=1500,
        )
        self.assertEqual(self.draft_keys(), [])

    def test_reverted_note_causes_no_prompts(self):
        Note.objects.create(owner=self.user, title='A', body='')
        Note.objects.create(owner=self.user, title='B', body='b')
        self.open_app()
        self.row('A').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#body', 'temporary')
        self.page.wait_for_selector('#tree .dot')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.page.fill('#body', '')
        self.page.wait_for_function("!document.querySelector('#tree .dot')", timeout=1500)
        self.dialogs.clear()
        self.row('B').click()
        self.page.wait_for_function('document.getElementById("body").innerText === "b"')
        self.assertEqual(self.dialogs, [])
        self.page.click('#logout-form button')
        self.page.wait_for_url('**/accounts/login/')
        self.assertEqual(self.dialogs, [])

    def test_different_text_after_revert_is_dirty_and_saves(self):
        note = Note.objects.create(owner=self.user, title='T', body='')
        self.open_app()
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#body', 'first')
        self.page.wait_for_selector('#tree .dot')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.page.fill('#body', '')
        self.page.wait_for_function(
            "Object.keys(localStorage).filter(k => k.startsWith('notebook:')).length === 0",
            timeout=1500,
        )
        self.page.fill('#body', 'second')
        self.page.wait_for_selector('#tree .dot')
        self.assertTrue(self.page.locator('#btn-save').is_enabled())
        self.page.click('#btn-save')
        self.page.wait_for_function("document.getElementById('btn-save').disabled")
        note.refresh_from_db()
        self.assertEqual(note.body, 'second')

    def test_newer_draft_is_offered_and_can_be_restored(self):
        Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        self.row('T').click()
        self.page.fill('#body', 'unsaved work')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.page.reload()
        self.page.wait_for_selector('#tree .row')
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(self.dialogs[-1][0], 'confirm')
        self.assertIn('newer unsaved version', self.dialogs[-1][1])
        self.assertEqual(self.body_text(), 'unsaved work')
        self.assertTrue(self.page.locator('#btn-save').is_enabled())

    def test_draft_can_be_declined(self):
        Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        self.row('T').click()
        self.page.fill('#body', 'unsaved work')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.dialog_accept = False
        self.page.reload()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(self.body_text(), 'server')
        self.assertEqual(self.draft_keys(), [])

    def test_older_draft_is_not_offered(self):
        note = Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        self.page.evaluate(
            """([key]) => localStorage.setItem(key, JSON.stringify(
                {title: 'T', body: 'stale', base: 'old', savedAt: 1000}))""",
            [f'notebook:{self.user.pk}:draft:{note.id}'],
        )
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(self.dialogs, [])
        self.assertEqual(self.body_text(), 'server')
        self.assertEqual(self.draft_keys(), [])

    def test_switching_from_dirty_note_asks_and_discards_draft_on_confirm(self):
        a = Note.objects.create(owner=self.user, title='A', body='a')
        Note.objects.create(owner=self.user, title='B', body='b')
        self.open_app()
        self.row('A').click()
        self.page.fill('#body', 'changed')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.row('B').click()
        self.page.wait_for_function('document.getElementById("body").innerText === "b"')
        self.assertEqual(self.dialogs[-1][0], 'confirm')
        self.assertIn('unsaved', self.dialogs[-1][1])
        self.assertEqual(self.draft_keys(), [])
        a.refresh_from_db()
        self.assertEqual(a.body, 'a')
        self.assertEqual(self.page.locator('#tree .dot').count(), 0)

    def test_switching_from_dirty_note_can_be_cancelled(self):
        Note.objects.create(owner=self.user, title='A', body='a')
        Note.objects.create(owner=self.user, title='B', body='b')
        self.open_app()
        self.row('A').click()
        self.page.fill('#body', 'changed')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.dialog_accept = False
        self.row('B').click()
        self.page.wait_for_timeout(300)
        self.assertEqual(len(self.dialogs), 1)
        self.assertEqual(self.body_text(), 'changed')
        self.assertEqual(len(self.draft_keys()), 1)
        self.assertIn('selected', self.row('A').get_attribute('class'))
        self.assertNotIn('selected', self.row('B').get_attribute('class'))

    def test_creating_note_from_dirty_note_asks_first(self):
        Note.objects.create(owner=self.user, title='A', body='a')
        self.open_app()
        self.row('A').click()
        self.page.fill('#body', 'changed')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.dialog_accept = False
        self.page.click('#btn-new-note')
        self.page.wait_for_timeout(300)
        self.assertEqual(Note.objects.count(), 1)
        self.assertEqual(self.body_text(), 'changed')
        self.assertEqual(len(self.draft_keys()), 1)

        self.dialog_accept = True
        self.page.click('#btn-new-note')
        self.page.wait_for_function('document.getElementById("title").value === "Untitled"')
        self.assertEqual(Note.objects.count(), 2)
        self.assertEqual(self.draft_keys(), [])

    def test_clean_note_switch_has_no_prompt(self):
        Note.objects.create(owner=self.user, title='A', body='a')
        Note.objects.create(owner=self.user, title='B', body='b')
        self.open_app()
        self.row('A').click()
        self.row('B').click()
        self.page.wait_for_function('document.getElementById("body").innerText === "b"')
        self.page.click('#btn-new-note')
        self.page.wait_for_function('document.getElementById("title").value === "Untitled"')
        self.assertEqual(self.dialogs, [])

    def test_clicking_the_open_dirty_note_does_not_prompt(self):
        Note.objects.create(owner=self.user, title='A', body='a')
        self.open_app()
        self.row('A').click()
        self.page.fill('#body', 'changed')
        self.row('A').click()
        self.page.wait_for_timeout(200)
        self.assertEqual(self.dialogs, [])
        self.assertEqual(self.body_text(), 'changed')

    def test_logout_deletes_drafts_after_confirmation(self):
        Note.objects.create(owner=self.user, title='T')
        self.open_app()
        self.row('T').click()
        self.page.fill('#body', 'unsaved')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.page.click('#logout-form button')
        self.page.wait_for_url('**/accounts/login/')
        self.assertIn('unsaved draft', self.dialogs[-1][1])
        self.assertEqual(self.draft_keys(), [])

    def test_logout_can_be_cancelled_when_drafts_exist(self):
        Note.objects.create(owner=self.user, title='T')
        self.open_app()
        self.row('T').click()
        self.page.fill('#body', 'unsaved')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.dialog_accept = False
        self.page.click('#logout-form button')
        self.page.wait_for_timeout(300)
        self.assertEqual(self.page.url, self.live_server_url + '/')
        self.assertEqual(len(self.draft_keys()), 1)

    def test_logout_without_drafts_has_no_prompt(self):
        self.open_app()
        self.page.click('#logout-form button')
        self.page.wait_for_url('**/accounts/login/')
        self.assertEqual(self.dialogs, [])

    def test_drafts_of_other_users_are_not_used(self):
        note = Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        self.page.evaluate(
            """([key, savedAt]) => localStorage.setItem(key, JSON.stringify(
                {title: 'T', body: 'foreign', base: 'x', savedAt}))""",
            [f'notebook:{self.user.pk + 99}:draft:{note.id}', 9999999999999],
        )
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(self.dialogs, [])
        self.assertEqual(self.body_text(), 'server')

    def set_draft(self, key, savedAt=9999999999999):
        self.page.evaluate(
            """([key, savedAt]) => localStorage.setItem(key, JSON.stringify(
                {title: 'T', body: 'draft', base: 'x', savedAt}))""",
            [key, savedAt],
        )

    def test_orphan_draft_is_removed_on_load(self):
        Note.objects.create(owner=self.user, title='T')
        self.open_app()
        orphan = f'notebook:{self.user.pk}:draft:{uuid.uuid4()}'
        self.set_draft(orphan)
        self.page.reload()
        self.page.wait_for_selector('#tree .row')
        self.page.wait_for_function(
            'key => localStorage.getItem(key) === null', arg=orphan
        )
        self.assertNotIn(orphan, self.draft_keys())

    def test_orphan_draft_does_not_trigger_logout_warning(self):
        Note.objects.create(owner=self.user, title='T')
        self.open_app()
        self.set_draft(f'notebook:{self.user.pk}:draft:{uuid.uuid4()}')
        self.page.reload()
        self.page.wait_for_selector('#tree .row')
        self.dialogs.clear()  # ignore beforeunload fired by the reload itself
        self.page.click('#logout-form button')
        self.page.wait_for_url('**/accounts/login/')
        self.assertEqual(self.dialogs, [])

    def test_valid_and_foreign_drafts_survive_cleanup(self):
        note = Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        valid = f'notebook:{self.user.pk}:draft:{note.id}'
        foreign = f'notebook:{self.user.pk + 99}:draft:{note.id}'
        self.set_draft(valid)
        self.set_draft(foreign)
        self.page.reload()
        self.page.wait_for_selector('#tree .row')
        self.assertIn(valid, self.draft_keys())
        self.assertIn(foreign, self.draft_keys())


class ConflictUITests(UITestCase):
    def change_on_server(self, note):
        note.refresh_from_db()
        note.title = 'Changed elsewhere'
        note.body = 'elsewhere'
        note.save()

    def test_conflict_warning_and_overwrite(self):
        note = Note.objects.create(owner=self.user, title='T', body='orig')
        self.open_app()
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.change_on_server(note)
        self.page.fill('#body', 'mine')
        self.page.click('#btn-save')
        self.page.wait_for_function("document.getElementById('btn-save').disabled")
        self.assertIn('changed on the server', self.dialogs[-1][1])
        note.refresh_from_db()
        self.assertEqual(note.body, 'mine')

    def test_conflict_cancel_keeps_server_version_and_local_edit(self):
        note = Note.objects.create(owner=self.user, title='T', body='orig')
        self.open_app()
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.change_on_server(note)
        self.page.fill('#body', 'mine')
        self.dialog_accept = False
        self.page.click('#btn-save')
        self.page.wait_for_function(
            "document.getElementById('status').textContent.startsWith('Not saved')"
        )
        note.refresh_from_db()
        self.assertEqual(note.body, 'elsewhere')
        self.assertEqual(self.body_text(), 'mine')
        self.assertTrue(self.page.locator('#btn-save').is_enabled())


class IconUITests(UITestCase):
    TOOLBAR = [
        ('#btn-save', 'Save'),
        ('#btn-new-note', 'New note'),
        ('#btn-new-folder', 'New folder'),
        ('#btn-rename', 'Rename'),
        ('#btn-delete', 'Delete'),
    ]

    def test_toolbar_buttons_are_icon_only_with_aria_labels(self):
        self.open_app()
        for selector, label in self.TOOLBAR:
            with self.subTest(button=selector):
                button = self.page.locator(selector)
                self.assertGreaterEqual(button.locator('svg').count(), 1)
                self.assertEqual(button.inner_text().strip(), '')
                self.assertEqual(button.get_attribute('aria-label'), label)
                self.assertTrue(button.get_attribute('title'))

    def test_logout_button_keeps_text(self):
        self.open_app()
        self.assertEqual(self.page.locator('#logout-form button').inner_text().strip(), 'Log out')

    def test_folder_row_has_chevron_and_folder_icon(self):
        Folder.objects.create(owner=self.user, name='F')
        self.open_app()
        row = self.row('F')
        self.assertEqual(row.locator('svg.icon-chevron').count(), 1)
        self.assertEqual(row.locator('svg.icon-folder').count(), 1)

    def test_folder_icon_and_chevron_change_when_expanded(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        row = self.row('F')
        self.assertEqual(row.locator('.icon-folder').count(), 1)
        self.assertEqual(row.locator('.icon-folder-open').count(), 0)
        self.assertEqual(row.locator('.icon-chevron.expanded').count(), 0)
        row.locator('.icon-chevron').click()
        self.page.wait_for_selector('#tree .row:has-text("Inside")')
        row = self.row('F')
        self.assertEqual(row.locator('.icon-folder-open').count(), 1)
        self.assertEqual(row.locator('.icon-folder').count(), 0)
        self.assertEqual(row.locator('.icon-chevron.expanded').count(), 1)

    def test_note_row_has_note_icon(self):
        Note.objects.create(owner=self.user, title='N')
        self.open_app()
        self.assertEqual(self.row('N').locator('svg.icon-note').count(), 1)

    def test_row_text_has_no_emoji_or_arrows(self):
        Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='N')
        self.open_app()
        for name in ('F', 'N'):
            with self.subTest(row=name):
                text = self.row(name).inner_text()
                self.assertFalse(any(c in text for c in '▸▾📁📄'), repr(text))
                self.assertEqual(text.strip(), name)


class SelectionUITestCase(UITestCase):
    def selected_names(self):
        return self.page.evaluate(
            "[...document.querySelectorAll('#tree .row.selected .label')].map(e => e.textContent)"
        )

    def is_selected(self, text):
        return 'selected' in self.row(text).get_attribute('class').split()

    def ctrl_click(self, text):
        self.row(text).click(modifiers=[MOD])

    def shift_click(self, text, ctrl=False):
        modifiers = ['Shift', MOD] if ctrl else ['Shift']
        self.row(text).click(modifiers=modifiers)


class SelectionUITests(SelectionUITestCase):
    def test_plain_click_selects_only_that_item(self):
        Folder.objects.create(owner=self.user, name='Projects')
        Folder.objects.create(owner=self.user, name='Archive')
        self.open_app()
        self.row('Projects').locator('.label').click()
        self.ctrl_click('Archive')
        self.row('Projects').locator('.label').click()
        self.assertEqual(self.selected_names(), ['Projects'])

    def test_ctrl_click_note_adds_to_selection_and_keeps_open_note(self):
        Note.objects.create(owner=self.user, title='Alpha', body='a')
        Note.objects.create(owner=self.user, title='Beta', body='b')
        self.open_app()
        self.row('Alpha').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.ctrl_click('Beta')
        self.assertEqual(sorted(self.selected_names()), ['Alpha', 'Beta'])
        self.assertEqual(self.page.input_value('#title'), 'Alpha')
        self.assertEqual(self.body_text(), 'a')

    def test_ctrl_click_toggles_item_off(self):
        Note.objects.create(owner=self.user, title='Alpha')
        Note.objects.create(owner=self.user, title='Beta')
        self.open_app()
        self.ctrl_click('Alpha')
        self.ctrl_click('Beta')
        self.ctrl_click('Alpha')
        self.assertEqual(self.selected_names(), ['Beta'])

    def test_ctrl_click_folder_does_not_expand_it(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.ctrl_click('Projects')
        self.page.wait_for_timeout(200)
        self.assertTrue(self.is_selected('Projects'))
        self.assertEqual(self.row('Inside').count(), 0)

    def test_two_quick_ctrl_clicks_on_folder_are_two_toggles_not_double_click(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        box = self.row('Projects').locator('.label').bounding_box()
        x, y = box['x'] + box['width'] / 2, box['y'] + box['height'] / 2
        self.page.keyboard.down(MOD)
        self.page.mouse.dblclick(x, y)
        self.page.keyboard.up(MOD)
        self.page.wait_for_timeout(300)
        self.assertFalse(self.is_selected('Projects'))
        self.assertEqual(self.row('Inside').count(), 0)

    def test_shift_click_selects_visible_range_and_replaces_selection(self):
        for i in range(1, 5):
            Note.objects.create(owner=self.user, title=f'N{i}')
        self.open_app()
        self.row('N2').click()
        self.shift_click('N3')
        self.page.wait_for_timeout(100)
        self.assertEqual(sorted(self.selected_names()), ['N2', 'N3'])
        self.row('N1').click()
        self.shift_click('N3')
        self.assertEqual(sorted(self.selected_names()), ['N1', 'N2', 'N3'])
        self.assertFalse(self.is_selected('N4'))

    def test_ctrl_shift_click_adds_range_to_existing_selection(self):
        for title in ('A1', 'A2', 'A3', 'B1'):
            Note.objects.create(owner=self.user, title=title)
        self.open_app()
        self.row('B1').click()
        self.ctrl_click('A1')
        self.shift_click('A3', ctrl=True)
        self.assertEqual(sorted(self.selected_names()), ['A1', 'A2', 'A3', 'B1'])

    def test_escape_clears_selection(self):
        Folder.objects.create(owner=self.user, name='Projects')
        Folder.objects.create(owner=self.user, name='Archive')
        self.open_app()
        self.row('Projects').locator('.label').click()
        self.ctrl_click('Archive')
        self.page.keyboard.press('Escape')
        self.page.wait_for_timeout(100)
        self.assertEqual(self.selected_names(), [])

    def test_escape_in_title_does_not_clear_selection(self):
        Note.objects.create(owner=self.user, title='Alpha')
        Folder.objects.create(owner=self.user, name='Projects')
        self.open_app()
        self.row('Alpha').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.ctrl_click('Projects')
        self.page.click('#title')
        self.page.keyboard.press('Escape')
        self.page.wait_for_timeout(100)
        self.assertEqual(sorted(self.selected_names()), ['Alpha', 'Projects'])

    def test_rename_enabled_only_for_exactly_one_folder(self):
        Folder.objects.create(owner=self.user, name='Projects')
        Folder.objects.create(owner=self.user, name='Archive')
        Note.objects.create(owner=self.user, title='Alpha')
        self.open_app()
        self.row('Projects').locator('.label').click()
        self.assertTrue(self.page.locator('#btn-rename').is_enabled())
        self.ctrl_click('Archive')
        self.assertTrue(self.page.locator('#btn-rename').is_disabled())
        self.ctrl_click('Archive')
        self.assertTrue(self.page.locator('#btn-rename').is_enabled())
        self.ctrl_click('Alpha')
        self.assertTrue(self.page.locator('#btn-rename').is_disabled())
        self.assertTrue(self.page.locator('#btn-delete').is_enabled())

    def test_new_note_goes_into_last_clicked_folder(self):
        Folder.objects.create(owner=self.user, name='Projects')
        Folder.objects.create(owner=self.user, name='Archive')
        self.open_app()
        self.row('Projects').locator('.label').click()
        self.ctrl_click('Archive')
        self.page.click('#btn-new-note')
        self.page.wait_for_selector('#editor:not([hidden])')
        note = Note.objects.get()
        self.assertEqual(note.folder, Folder.objects.get(name='Archive'))

    def test_new_note_goes_into_folder_of_last_clicked_note(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        Note.objects.create(owner=self.user, title='Loose')
        self.open_app()
        self.row('Projects').locator('.icon-chevron').click()
        self.row('Inside').wait_for()
        self.ctrl_click('Loose')
        self.ctrl_click('Inside')
        self.page.click('#btn-new-note')
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertEqual(Note.objects.filter(title='Untitled').get().folder, folder)


class BulkDeleteUITests(SelectionUITestCase):
    def make_bulk_fixture(self):
        for title in ('N1', 'N2', 'N3'):
            Note.objects.create(owner=self.user, title=title)
        projects = Folder.objects.create(owner=self.user, name='Projects')
        Folder.objects.create(owner=self.user, name='Sub', parent=projects)
        Note.objects.create(owner=self.user, title='Keep')

    def test_bulk_delete_has_one_confirm_with_total_counts(self):
        self.make_bulk_fixture()
        self.open_app()
        self.row('N1').click()
        self.ctrl_click('N2')
        self.ctrl_click('N3')
        self.ctrl_click('Projects')
        self.page.click('#btn-delete')
        self.page.wait_for_function('document.querySelectorAll("#tree .row").length === 1')
        confirms = [m for t, m in self.dialogs if t == 'confirm']
        self.assertEqual(len(confirms), 1)
        self.assertIn('3 note', confirms[0])
        self.assertIn('2 folder', confirms[0])
        self.assertEqual(sorted(Note.objects.values_list('title', flat=True)), ['Keep'])
        self.assertEqual(Folder.objects.count(), 0)

    def test_dismissed_bulk_delete_deletes_nothing(self):
        self.make_bulk_fixture()
        self.open_app()
        self.row('N1').click()
        self.ctrl_click('N2')
        self.dialog_accept = False
        self.page.click('#btn-delete')
        self.page.wait_for_timeout(300)
        self.assertEqual(Note.objects.count(), 4)
        self.assertEqual(Folder.objects.count(), 2)
        self.assertEqual(self.row('N1').count(), 1)

    def test_bulk_delete_closes_open_dirty_note_and_removes_its_draft(self):
        Note.objects.create(owner=self.user, title='N1', body='a')
        Note.objects.create(owner=self.user, title='N2')
        self.open_app()
        self.row('N1').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#body', 'unsaved')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.ctrl_click('N2')
        self.page.click('#btn-delete')
        self.page.wait_for_selector('#editor[hidden]', state='attached')
        self.assertEqual(Note.objects.count(), 0)
        self.assertEqual(self.draft_keys(), [])

    def test_bulk_delete_closes_open_note_inside_deleted_folder(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        Note.objects.create(owner=self.user, title='Inside', body='x', folder=folder)
        Note.objects.create(owner=self.user, title='Loose')
        self.open_app()
        self.row('Projects').locator('.icon-chevron').click()
        self.row('Inside').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#body', 'unsaved')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.ctrl_click('Loose')
        self.ctrl_click('Projects')
        self.page.click('#btn-delete')
        self.page.wait_for_selector('#editor[hidden]', state='attached')
        self.assertEqual(Note.objects.count(), 0)
        self.assertEqual(self.draft_keys(), [])


class DragDropUITests(SelectionUITestCase):
    def drop_on_tree_background(self):
        tree = self.page.locator('#tree')
        box = tree.bounding_box()
        return tree, {'x': 10, 'y': box['height'] - 5}

    def center(self, locator):
        box = locator.bounding_box()
        return box['x'] + box['width'] / 2, box['y'] + box['height'] / 2

    def test_drag_note_onto_folder_moves_it_and_keeps_it_selected(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        note = Note.objects.create(owner=self.user, title='Alpha')
        self.open_app()
        self.row('Alpha').drag_to(self.row('Projects'))
        self.page.wait_for_function('document.querySelector(".icon-chevron.expanded") !== null')
        note.refresh_from_db()
        self.assertEqual(note.folder, folder)
        self.row('Alpha').wait_for()
        self.assertTrue(self.is_selected('Alpha'))

    def test_drag_note_onto_empty_tree_space_moves_to_top_level(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        note = Note.objects.create(owner=self.user, title='Alpha', folder=folder)
        self.open_app()
        self.row('Projects').locator('.icon-chevron').click()
        self.row('Alpha').wait_for()
        tree, position = self.drop_on_tree_background()
        self.row('Alpha').drag_to(tree, target_position=position)
        self.page.wait_for_function(
            '[...document.querySelectorAll("#tree .row")].some('
            'r => r.textContent.includes("Alpha") && r.style.getPropertyValue("--depth") === "0")'
        )
        note.refresh_from_db()
        self.assertIsNone(note.folder)

    def test_dragging_selected_item_moves_whole_selection(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        a = Note.objects.create(owner=self.user, title='A1')
        b = Note.objects.create(owner=self.user, title='B1')
        self.open_app()
        self.row('A1').click()
        self.ctrl_click('B1')
        self.row('A1').drag_to(self.row('Projects'))
        self.page.wait_for_function('document.querySelector(".icon-chevron.expanded") !== null')
        a.refresh_from_db()
        b.refresh_from_db()
        self.assertEqual((a.folder, b.folder), (folder, folder))
        self.assertEqual(sorted(self.selected_names()), ['A1', 'B1'])

    def test_dragging_unselected_item_moves_only_it(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        a = Note.objects.create(owner=self.user, title='A1')
        b = Note.objects.create(owner=self.user, title='B1')
        c = Note.objects.create(owner=self.user, title='C1')
        self.open_app()
        self.row('A1').click()
        self.ctrl_click('B1')
        self.row('C1').drag_to(self.row('Projects'))
        self.page.wait_for_function('document.querySelector(".icon-chevron.expanded") !== null')
        a.refresh_from_db()
        b.refresh_from_db()
        c.refresh_from_db()
        self.assertIsNone(a.folder)
        self.assertIsNone(b.folder)
        self.assertEqual(c.folder, folder)
        self.assertEqual(self.selected_names(), ['C1'])

    def test_drop_folder_into_itself_does_nothing(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        self.open_app()
        self.row('Projects').drag_to(self.row('Projects'))
        self.page.wait_for_timeout(200)
        folder.refresh_from_db()
        self.assertIsNone(folder.parent)

    def test_drop_folder_into_own_subfolder_does_nothing(self):
        outer = Folder.objects.create(owner=self.user, name='Outer')
        inner = Folder.objects.create(owner=self.user, name='Inner', parent=outer)
        self.open_app()
        self.row('Outer').locator('.icon-chevron').click()
        self.row('Inner').wait_for()
        self.row('Outer').drag_to(self.row('Inner'))
        self.page.wait_for_timeout(200)
        outer.refresh_from_db()
        inner.refresh_from_db()
        self.assertIsNone(outer.parent)
        self.assertEqual(inner.parent, outer)

    def test_drop_onto_current_parent_does_nothing(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        note = Note.objects.create(owner=self.user, title='Alpha', folder=folder)
        self.open_app()
        self.row('Projects').locator('.icon-chevron').click()
        self.row('Alpha').wait_for()
        self.row('Alpha').drag_to(self.row('Projects'))
        self.page.wait_for_timeout(200)
        note.refresh_from_db()
        self.assertEqual(note.folder, folder)

    def test_hovering_valid_folder_shows_drop_target_class(self):
        Folder.objects.create(owner=self.user, name='Projects')
        Note.objects.create(owner=self.user, title='Alpha')
        self.open_app()
        x, y = self.center(self.row('Alpha'))
        self.page.mouse.move(x, y)
        self.page.mouse.down()
        tx, ty = self.center(self.row('Projects'))
        self.page.mouse.move(tx, ty, steps=10)
        try:
            self.page.wait_for_selector('#tree .row.drop-target', timeout=2000)
            self.assertIn('drop-target', self.row('Projects').get_attribute('class').split())
        finally:
            self.page.mouse.up()

    def test_hovering_invalid_folder_shows_no_drop_target_class(self):
        outer = Folder.objects.create(owner=self.user, name='Outer')
        Folder.objects.create(owner=self.user, name='Inner', parent=outer)
        self.open_app()
        self.row('Outer').locator('.icon-chevron').click()
        self.row('Inner').wait_for()
        x, y = self.center(self.row('Outer'))
        self.page.mouse.move(x, y)
        self.page.mouse.down()
        tx, ty = self.center(self.row('Inner'))
        self.page.mouse.move(tx, ty, steps=10)
        self.page.wait_for_timeout(200)
        try:
            self.assertEqual(self.page.locator('#tree .row.drop-target').count(), 0)
        finally:
            self.page.mouse.up()

    def test_open_dirty_note_stays_open_with_draft_after_move(self):
        folder = Folder.objects.create(owner=self.user, name='Projects')
        note = Note.objects.create(owner=self.user, title='Alpha', body='saved')
        self.open_app()
        self.row('Alpha').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#body', 'unsaved')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        updated_before = Note.objects.get(pk=note.pk).updated_at
        self.row('Alpha').drag_to(self.row('Projects'))
        self.page.wait_for_function('document.querySelector(".icon-chevron.expanded") !== null')
        self.row('Alpha').wait_for()
        self.assertTrue(self.page.locator('#editor:not([hidden])').is_visible())
        self.assertEqual(self.page.input_value('#title'), 'Alpha')
        self.assertEqual(self.body_text(), 'unsaved')
        self.assertEqual(self.row('Alpha').locator('.dot').count(), 1)
        self.assertEqual(len(self.draft_keys()), 1)
        note.refresh_from_db()
        self.assertEqual(note.folder, folder)
        self.assertEqual(note.updated_at, updated_before)

    def test_save_after_move_does_not_conflict(self):
        Folder.objects.create(owner=self.user, name='Projects')
        note = Note.objects.create(owner=self.user, title='Alpha', body='saved')
        self.open_app()
        self.row('Alpha').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#body', 'unsaved')
        self.row('Alpha').drag_to(self.row('Projects'))
        self.page.wait_for_function('document.querySelector(".icon-chevron.expanded") !== null')
        self.row('Alpha').wait_for()
        self.page.click('#btn-save')
        self.page.wait_for_function("document.getElementById('btn-save').disabled")
        self.assertEqual(self.dialogs, [])
        note.refresh_from_db()
        self.assertEqual(note.body, 'unsaved')


class RestoreViewUITests(SelectionUITestCase):
    # View state (open note, selection, anchor, expanded folders) is kept per tab in
    # sessionStorage under notebook:<userId>:ui and restored after reload.

    def reload_tree(self):
        self.page.reload()
        self.page.wait_for_selector('#tree .row')

    def ui_keys(self, user=None, page=None):
        pk = (user or self.user).pk
        return (page or self.page).evaluate(
            "prefix => Object.keys(sessionStorage).filter(k => k.startsWith(prefix))",
            f'notebook:{pk}:',
        )

    def pageerrors(self):
        errors = []
        self.page.on('pageerror', lambda exc: errors.append(str(exc)))
        return errors

    def test_01_expanded_chain_selection_and_open_note_survive_reload(self):
        outer = Folder.objects.create(owner=self.user, name='Outer')
        inner = Folder.objects.create(owner=self.user, name='Inner', parent=outer)
        Note.objects.create(owner=self.user, title='Deep', body='deep text', folder=inner)
        self.open_app()
        self.row('Outer').locator('.icon-chevron').click()
        self.row('Inner').wait_for()
        self.row('Inner').locator('.icon-chevron').click()
        self.row('Deep').click()
        self.page.wait_for_selector('#editor:not([hidden])')

        self.reload_tree()
        self.row('Deep').wait_for()
        self.assertTrue(self.row('Inner').is_visible())
        self.assertTrue(self.is_selected('Deep'))
        self.assertEqual(self.page.input_value('#title'), 'Deep')
        self.assertEqual(self.body_text(), 'deep text')

    def test_02_multi_selection_anchor_and_open_note_survive_reload(self):
        for i in range(1, 6):
            Note.objects.create(owner=self.user, title=f'N{i}', body=f'body {i}')
        self.open_app()
        self.row('N2').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.shift_click('N3')
        self.page.wait_for_timeout(100)
        self.assertEqual(sorted(self.selected_names()), ['N2', 'N3'])

        self.reload_tree()
        self.row('N1').wait_for()
        self.assertEqual(sorted(self.selected_names()), ['N2', 'N3'])
        self.assertEqual(self.page.input_value('#title'), 'N2')
        # Anchor must still be N2: shift-click N5 selects N2..N5, not N3..N5.
        self.shift_click('N5')
        self.assertEqual(sorted(self.selected_names()), ['N2', 'N3', 'N4', 'N5'])

    def test_03_expanded_folders_restored_and_collapsed_stay_collapsed(self):
        a = Folder.objects.create(owner=self.user, name='A')
        b = Folder.objects.create(owner=self.user, name='B')
        Note.objects.create(owner=self.user, title='a1', folder=a)
        Note.objects.create(owner=self.user, title='b1', folder=b)
        self.open_app()
        self.row('A').locator('.icon-chevron').click()
        self.row('a1').wait_for()
        self.row('B').locator('.icon-chevron').click()
        self.row('b1').wait_for()
        self.row('B').locator('.icon-chevron').click()
        self.page.wait_for_function('document.querySelectorAll("#tree .row").length === 3')

        self.reload_tree()
        self.row('a1').wait_for()
        self.assertEqual(self.row('b1').count(), 0)
        self.assertEqual(self.row('a1').count(), 1)

    def test_04_unsaved_draft_prompt_appears_after_reload(self):
        note = Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.fill('#body', 'unsaved local')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.includes(":draft:"))')
        self.dialogs.clear()

        self.reload_tree()
        self.row('T').wait_for()
        self.page.wait_for_function('document.getElementById("editor").hidden === false')
        self.page.wait_for_timeout(300)
        prompts = [m for t, m in self.dialogs if 'newer unsaved version' in m]
        self.assertEqual(len(prompts), 1)
        self.assertEqual(self.body_text(), 'unsaved local')
        self.assertEqual(note.body, 'server')

    def test_05_deleted_items_are_skipped_on_reload_without_errors(self):
        a = Note.objects.create(owner=self.user, title='A', body='a')
        Note.objects.create(owner=self.user, title='C', body='c')
        folder = Folder.objects.create(owner=self.user, name='Gone')
        self.open_app()
        self.row('A').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.ctrl_click('Gone')
        self.ctrl_click('C')
        self.page.wait_for_timeout(100)
        errors = self.pageerrors()

        a.delete()
        folder.delete()
        self.reload_tree()
        self.row('C').wait_for()
        self.page.wait_for_timeout(300)
        self.assertEqual(errors, [])
        self.assertEqual(self.row('A').count(), 0)
        self.assertEqual(self.row('Gone').count(), 0)
        self.assertTrue(self.page.locator('#editor').is_hidden())
        self.assertEqual(self.selected_names(), ['C'])

    def test_06_logout_clears_view_state_and_next_login_starts_empty(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        self.open_app()
        self.row('F').locator('.icon-chevron').click()
        self.row('Inside').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.wait_for_function(
            f'Object.keys(sessionStorage).some(k => k.startsWith("notebook:{self.user.pk}:"))'
        )

        self.page.click('#logout-form button')
        self.page.wait_for_url('**/accounts/login/')
        self.assertEqual(self.ui_keys(), [])

        self.login()
        self.page.wait_for_selector('#tree')
        self.page.wait_for_timeout(300)
        self.assertEqual(self.row('F').count(), 1)
        self.assertEqual(self.row('Inside').count(), 0)
        self.assertTrue(self.page.locator('#editor').is_hidden())
        self.assertEqual(self.selected_names(), [])

    def test_06b_other_user_on_same_browser_sees_no_view_state(self):
        bob = User.objects.create_user('bob', password='pw')
        folder = Folder.objects.create(owner=self.user, name='AliceF')
        Note.objects.create(owner=self.user, title='AliceNote', folder=folder)
        self.open_app()
        self.row('AliceF').locator('.icon-chevron').click()
        self.row('AliceNote').click()
        self.page.wait_for_selector('#editor:not([hidden])')

        self.page.click('#logout-form button')
        self.page.wait_for_url('**/accounts/login/')
        self.login('bob', 'pw')
        self.page.wait_for_selector('#tree')
        self.page.wait_for_timeout(300)
        self.assertEqual(self.row('AliceNote').count(), 0)
        self.assertEqual(self.row('AliceF').count(), 0)
        self.assertTrue(self.page.locator('#editor').is_hidden())
        self.assertEqual(self.ui_keys(bob), [])

    def test_07_corrupt_storage_value_loads_with_empty_state(self):
        Note.objects.create(owner=self.user, title='N', body='n')
        self.open_app()
        self.page.evaluate(
            "key => sessionStorage.setItem(key, '{not valid json')",
            f'notebook:{self.user.pk}:ui',
        )
        errors = self.pageerrors()
        self.reload_tree()
        self.row('N').wait_for()
        self.page.wait_for_timeout(300)
        self.assertEqual(errors, [])
        self.assertTrue(self.page.locator('#editor').is_hidden())
        self.assertEqual(self.selected_names(), [])

    def test_08_second_tab_does_not_inherit_view_state(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        Note.objects.create(owner=self.user, title='Other')
        self.open_app()
        self.row('F').locator('.icon-chevron').click()
        self.row('Inside').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.ctrl_click('Other')
        self.page.wait_for_timeout(100)

        tab2 = self.context.new_page()
        tab2.set_default_timeout(10000)
        tab2.goto(self.live_server_url + '/')
        tab2.wait_for_selector('#tree .row')
        tab2.wait_for_timeout(300)
        self.assertEqual(tab2.locator('#tree .row', has_text='Inside').count(), 0)
        self.assertEqual(tab2.locator('#tree .row.selected').count(), 0)
        self.assertTrue(tab2.locator('#editor').is_hidden())
        tab2.close()


class DownloadUITests(UITestCase):
    def open_note(self, title='Old', body='old'):
        note = Note.objects.create(owner=self.user, title=title, body=body)
        self.open_app()
        self.row(title).click()
        self.page.wait_for_selector('#editor:not([hidden])')
        return note

    def download_text(self):
        with self.page.expect_download() as info:
            self.page.click('#btn-download')
        download = info.value
        with open(download.path(), encoding='utf-8', newline='') as f:
            return download.suggested_filename, f.read()

    def test_download_button_is_icon_only_after_save_with_labels(self):
        self.open_app()
        button = self.page.locator('#btn-download')
        self.assertGreaterEqual(button.locator('svg').count(), 1)
        self.assertEqual(button.inner_text().strip(), '')
        self.assertEqual(button.get_attribute('aria-label'), 'Download')
        self.assertEqual(button.get_attribute('title'), 'Download as Markdown')
        self.assertTrue(
            self.page.evaluate("document.getElementById('btn-download').previousElementSibling.id === 'btn-save'")
        )

    def test_download_disabled_without_open_note_and_enabled_with_one(self):
        Note.objects.create(owner=self.user, title='N', body='x')
        self.open_app()
        self.assertTrue(self.page.locator('#btn-download').is_disabled())
        self.row('N').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.assertTrue(self.page.locator('#btn-download').is_enabled())

    def test_download_saves_unsaved_editor_content_and_title(self):
        self.open_note(title='Old', body='old')
        self.page.fill('#title', 'New')
        self.page.fill('#body', 'edited **body**\n\nline two')
        filename, content = self.download_text()
        self.assertEqual(filename, 'New.md')
        self.assertEqual(content, 'edited **body**\n\nline two')

    def test_download_does_not_add_title_heading_to_body(self):
        self.open_note(title='Meeting notes', body='just text')
        filename, content = self.download_text()
        self.assertEqual(filename, 'Meeting notes.md')
        self.assertEqual(content, 'just text')

    def test_empty_body_downloads_empty_file(self):
        self.open_note(title='E', body='')
        filename, content = self.download_text()
        self.assertEqual(filename, 'E.md')
        self.assertEqual(content, '')

    def test_download_does_not_save_or_clear_dirty_state(self):
        note = self.open_note(title='Old', body='old')
        self.page.fill('#body', 'changed')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.download_text()
        self.assertTrue(self.page.locator('#btn-save').is_enabled())
        note.refresh_from_db()
        self.assertEqual(note.body, 'old')
        self.assertEqual(self.row('Old').count(), 1)
        self.assertGreaterEqual(len(self.draft_keys()), 1)

    def test_filename_rules(self):
        cases = [
            ('a/b:c*d?e"f<g>h|i\\j', 'abcdefghij.md'),
            ('  Hello   World  ', 'Hello World.md'),
            ('Note.', 'Note.md'),
            ('...', 'Untitled.md'),
            ('???', 'Untitled.md'),
            ('con', '_con.md'),
            ('Café Ünï', 'Café Ünï.md'),
            ('Meeting notes', 'Meeting notes.md'),
            ('a\tb', 'a b.md'),
            ('x' * 300, 'x' * 100 + '.md'),
        ]
        self.open_note(title='Start', body='body')
        for title, expected in cases:
            with self.subTest(title=title[:40]):
                self.page.fill('#title', title)
                filename, _ = self.download_text()
                self.assertEqual(filename, expected)

    def test_filename_keeps_existing_extension(self):
        self.check_filenames([
            ('report.txt', 'report.txt'),
            ('notes.md', 'notes.md'),
            ('archive.tar.gz', 'archive.tar.gz'),
            ('v1.2', 'v1.2'),
            ('Notes.MD', 'Notes.MD'),
        ])

    def test_filename_adds_md_when_there_is_no_extension(self):
        # Chromium stops delivering downloads after about ten per page, so the cases are split over two tests.
        self.check_filenames([
            ('Dr. Smith', 'Dr. Smith.md'),
            ('file.', 'file.md'),
            ('.gitignore', 'gitignore.md'),
            ('file.markdown', 'file.markdown.md'),
            ('con.txt', '_con.txt'),
            ('Meeting', 'Meeting.md'),
        ])

    def check_filenames(self, cases):
        self.open_note(title='Start', body='body')
        for title, expected in cases:
            with self.subTest(title=title):
                body = f'body for {title}\n\n- item'
                self.page.fill('#title', title)
                self.page.fill('#body', body)
                filename, content = self.download_text()
                self.assertEqual(filename, expected)
                self.assertEqual(content, body)


class FolderCycleDataUITests(UITestCase):
    """A folder cycle in the stored data (CycleA's parent is CycleB and CycleB's parent is CycleA)
    must not hang the page. Neither folder is top-level, so the cycle is never drawn in the tree.
    It is only reached through the stored view (restoreView -> ancestorsOf) or a folder delete
    (descendantFolderIds), and both used to loop forever."""

    def make_cycle(self):
        a = Folder.objects.create(owner=self.user, name='CycleA')
        b = Folder.objects.create(owner=self.user, name='CycleB')
        a.parent = b
        a.save()
        b.parent = a
        b.save()
        return a, b

    def test_stored_view_selecting_a_cycle_folder_does_not_hang_the_page(self):
        a, _ = self.make_cycle()
        Folder.objects.create(owner=self.user, name='Normal')
        self.open_app()
        view = {
            'expanded': [],
            'selection': [{'type': 'folder', 'id': str(a.id)}],
            'anchor': {'type': 'folder', 'id': str(a.id)},
            'note': None,
        }
        self.page.evaluate(
            "([key, value]) => sessionStorage.setItem(key, value)",
            [f'notebook:{self.user.pk}:ui', json.dumps(view)],
        )
        # wait_until='commit': a hung page must not make the reload itself block until its timeout.
        self.page.reload(wait_until='commit')
        self.row('Normal').wait_for()
        self.assertEqual(self.page.evaluate('1 + 1'), 2)

    def test_deleting_a_normal_folder_still_works_when_the_data_has_a_cycle(self):
        self.make_cycle()
        normal = Folder.objects.create(owner=self.user, name='Normal')
        Note.objects.create(owner=self.user, title='Inside', folder=normal)
        self.open_app()
        self.row('Normal').click()
        self.page.click('#btn-delete')
        self.row('Normal').wait_for(state='detached')
        self.assertEqual(Folder.objects.filter(name='Normal').count(), 0)
        self.assertEqual(self.page.evaluate('1 + 1'), 2)

        self.page.click('#btn-new-note')
        self.row('Untitled').wait_for()


class FrontendRobustnessUITests(UITestCase):
    BLOCK_SESSION_STORAGE = """
    (() => {
      const removeItem = Storage.prototype.removeItem;
      const setItem = Storage.prototype.setItem;
      Storage.prototype.removeItem = function (key) {
        if (this === window.sessionStorage) throw new DOMException('blocked', 'SecurityError');
        return removeItem.call(this, key);
      };
      Storage.prototype.setItem = function (key, value) {
        if (this === window.sessionStorage) throw new DOMException('blocked', 'SecurityError');
        return setItem.call(this, key, value);
      };
    })();
    """

    def orphan_key(self):
        return f'notebook:{self.user.pk}:draft:{uuid.uuid4()}'

    def set_draft(self, key, savedAt=9999999999999):
        self.page.evaluate(
            """([key, savedAt]) => localStorage.setItem(key, JSON.stringify(
                {title: 'T', body: 'x', base: 'x', savedAt}))""",
            [key, savedAt],
        )

    def dialog_types(self):
        return [kind for kind, _ in self.dialogs]

    def test_logout_completes_when_sessionstorage_is_blocked(self):
        # Fails now: clearView() calls sessionStorage.removeItem unguarded, so the logout submit
        # handler throws (pageerror). The form still submits, but the page reports an error.
        self.context.add_init_script(self.BLOCK_SESSION_STORAGE)
        Note.objects.create(owner=self.user, title='T')
        errors = []
        self.raw_page.on('pageerror', lambda exc: errors.append(str(exc)))
        self.open_app()
        self.row('T').click()
        self.page.wait_for_selector('#editor:not([hidden])')
        self.page.click('#logout-form button')
        self.page.wait_for_url('**/accounts/login/')
        self.raw_page.goto(self.live_server_url + '/')
        self.assertIn('/accounts/login/', self.page.url)
        self.assertEqual(errors, [], 'logout must not throw into the page')

    def test_orphan_draft_does_not_trigger_beforeunload_on_reload(self):
        # Fails now: the beforeunload handler counts orphan drafts, so reload shows the dialog.
        Note.objects.create(owner=self.user, title='T')
        self.open_app()
        self.set_draft(self.orphan_key())
        self.dialogs.clear()
        self.page.reload()
        self.page.wait_for_selector('#tree .row')
        self.page.wait_for_timeout(300)
        self.assertNotIn('beforeunload', self.dialog_types())

    def test_control_dirty_existing_note_triggers_beforeunload_on_reload(self):
        Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        self.row('T').click()
        self.page.fill('#body', 'unsaved')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.dialogs.clear()
        self.page.reload()
        self.page.wait_for_selector('#tree .row')
        self.assertIn('beforeunload', self.dialog_types())

    def test_orphan_draft_does_not_show_logout_confirm(self):
        # Fails now: draftIds() counts the orphan, so logout asks "You have 1 unsaved draft(s)".
        Note.objects.create(owner=self.user, title='T')
        self.open_app()
        self.set_draft(self.orphan_key())
        self.dialogs.clear()
        self.page.click('#logout-form button')
        self.page.wait_for_url('**/accounts/login/')
        self.assertNotIn('confirm', self.dialog_types())

    def test_control_real_draft_shows_logout_confirm(self):
        Note.objects.create(owner=self.user, title='T', body='server')
        self.open_app()
        self.row('T').click()
        self.page.fill('#body', 'unsaved')
        self.page.wait_for_function('Object.keys(localStorage).some(k => k.startsWith("notebook:"))')
        self.dialogs.clear()
        self.dialog_accept = False
        self.page.click('#logout-form button')
        self.page.wait_for_timeout(300)
        self.assertIn('confirm', self.dialog_types())
