import json
import uuid

from django.contrib.auth import get_user_model
from django.core.exceptions import ValidationError
from django.test import TestCase
from django.urls import reverse

from .models import Folder, Note

User = get_user_model()


class ApiTestCase(TestCase):
    def setUp(self):
        self.user = User.objects.create_user('alice', password='pw')
        self.other = User.objects.create_user('bob', password='pw')
        self.client.login(username='alice', password='pw')

    def send(self, method, url, data=None):
        return getattr(self.client, method)(
            url, data=json.dumps(data or {}), content_type='application/json'
        )


class AuthTests(TestCase):
    def test_api_requires_login(self):
        for name in ('api-tree', 'api-notes', 'api-folders'):
            response = self.client.get(reverse(name))
            self.assertEqual(response.status_code, 401, name)

    def test_index_redirects_to_login(self):
        response = self.client.get(reverse('index'))
        self.assertEqual(response.status_code, 302)
        self.assertIn('/accounts/login/', response['Location'])

    def test_index_for_logged_in_user(self):
        user = User.objects.create_user('alice', password='pw')
        self.client.login(username='alice', password='pw')
        response = self.client.get(reverse('index'))
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, f'data-user-id="{user.pk}"')
        self.assertContains(response, 'notes/app.js')
        self.assertContains(response, 'notes/vendor/purify.min.js')
        self.assertContains(response, 'csrfmiddlewaretoken')


class TreeTests(ApiTestCase):
    def test_tree_contains_only_own_items_without_bodies(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, folder=folder, title='N', body='secret')
        Folder.objects.create(owner=self.other, name='Other')
        Note.objects.create(owner=self.other, title='OtherNote')

        data = self.client.get(reverse('api-tree')).json()

        self.assertEqual([f['name'] for f in data['folders']], ['F'])
        self.assertEqual(data['folders'][0]['id'], str(folder.id))
        self.assertIsNone(data['folders'][0]['parent'])
        self.assertEqual([n['title'] for n in data['notes']], ['N'])
        self.assertEqual(data['notes'][0]['folder'], str(folder.id))
        self.assertEqual(data['notes'][0]['id'], str(note.id))
        self.assertNotIn('body', data['notes'][0])


class FolderTests(ApiTestCase):
    def test_create_folder_at_root_and_nested(self):
        response = self.send('post', reverse('api-folders'), {'name': 'A'})
        self.assertEqual(response.status_code, 201)
        parent_id = response.json()['id']
        response = self.send('post', reverse('api-folders'), {'name': 'B', 'parent': parent_id})
        self.assertEqual(response.status_code, 201)
        self.assertEqual(Folder.objects.get(name='B').parent_id.hex, parent_id.replace('-', ''))
        self.assertEqual(Folder.objects.get(name='B').owner, self.user)

    def test_create_folder_requires_name(self):
        response = self.send('post', reverse('api-folders'), {'name': '  '})
        self.assertEqual(response.status_code, 400)

    def test_cannot_create_folder_in_foreign_parent(self):
        foreign = Folder.objects.create(owner=self.other, name='X')
        response = self.send('post', reverse('api-folders'), {'name': 'B', 'parent': str(foreign.id)})
        self.assertEqual(response.status_code, 404)

    def test_rename_folder(self):
        folder = Folder.objects.create(owner=self.user, name='Old')
        response = self.send('patch', reverse('api-folder', args=[folder.id]), {'name': 'New'})
        self.assertEqual(response.status_code, 200)
        folder.refresh_from_db()
        self.assertEqual(folder.name, 'New')

    def test_cannot_touch_foreign_folder(self):
        foreign = Folder.objects.create(owner=self.other, name='X')
        url = reverse('api-folder', args=[foreign.id])
        self.assertEqual(self.send('patch', url, {'name': 'Y'}).status_code, 404)
        self.assertEqual(self.client.get(url).status_code, 404)
        self.assertEqual(self.client.delete(url).status_code, 404)
        self.assertTrue(Folder.objects.filter(id=foreign.id).exists())

    def test_folder_detail_reports_contents_count(self):
        root = Folder.objects.create(owner=self.user, name='Root')
        child = Folder.objects.create(owner=self.user, name='Child', parent=root)
        Note.objects.create(owner=self.user, folder=root)
        Note.objects.create(owner=self.user, folder=child)
        data = self.client.get(reverse('api-folder', args=[root.id])).json()
        self.assertEqual(data['folder_count'], 1)
        self.assertEqual(data['note_count'], 2)

    def test_delete_folder_cascades(self):
        root = Folder.objects.create(owner=self.user, name='Root')
        child = Folder.objects.create(owner=self.user, name='Child', parent=root)
        Note.objects.create(owner=self.user, folder=child)
        response = self.client.delete(reverse('api-folder', args=[root.id]))
        self.assertEqual(response.status_code, 204)
        self.assertEqual(Folder.objects.count(), 0)
        self.assertEqual(Note.objects.count(), 0)


class NoteTests(ApiTestCase):
    def test_create_note_defaults_to_untitled_at_root(self):
        response = self.send('post', reverse('api-notes'))
        self.assertEqual(response.status_code, 201)
        data = response.json()
        self.assertEqual(data['title'], 'Untitled')
        self.assertEqual(data['body'], '')
        self.assertIsNone(data['folder'])
        self.assertIn('updated_at', data)
        self.assertEqual(Note.objects.get().owner, self.user)

    def test_create_note_in_folder(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        response = self.send('post', reverse('api-notes'), {'folder': str(folder.id)})
        self.assertEqual(response.status_code, 201)
        self.assertEqual(Note.objects.get().folder, folder)

    def test_cannot_create_note_in_foreign_folder(self):
        foreign = Folder.objects.create(owner=self.other, name='X')
        response = self.send('post', reverse('api-notes'), {'folder': str(foreign.id)})
        self.assertEqual(response.status_code, 404)

    def test_get_note_includes_body(self):
        note = Note.objects.create(owner=self.user, title='T', body='hello')
        data = self.client.get(reverse('api-note', args=[note.id])).json()
        self.assertEqual(data['body'], 'hello')
        self.assertEqual(data['title'], 'T')

    def test_cannot_access_foreign_note(self):
        note = Note.objects.create(owner=self.other, title='T')
        url = reverse('api-note', args=[note.id])
        self.assertEqual(self.client.get(url).status_code, 404)
        self.assertEqual(
            self.send('put', url, {'title': 'x', 'body': 'x', 'updated_at': 'x'}).status_code, 404
        )
        self.assertEqual(self.client.delete(url).status_code, 404)

    def test_save_updates_title_and_body(self):
        note = Note.objects.create(owner=self.user)
        url = reverse('api-note', args=[note.id])
        loaded = self.client.get(url).json()
        response = self.send(
            'put', url, {'title': 'New', 'body': 'Text', 'updated_at': loaded['updated_at']}
        )
        self.assertEqual(response.status_code, 200)
        note.refresh_from_db()
        self.assertEqual((note.title, note.body), ('New', 'Text'))
        self.assertNotEqual(response.json()['updated_at'], loaded['updated_at'])

    def test_save_rejects_stale_version(self):
        note = Note.objects.create(owner=self.user, title='Orig')
        url = reverse('api-note', args=[note.id])
        stale = self.client.get(url).json()['updated_at']
        Note.objects.filter(id=note.id).update(title='Changed elsewhere', body='x')
        note = Note.objects.get(id=note.id)
        note.save()
        response = self.send('put', url, {'title': 'Mine', 'body': 'Mine', 'updated_at': stale})
        self.assertEqual(response.status_code, 409)
        note.refresh_from_db()
        self.assertEqual(note.title, 'Changed elsewhere')
        self.assertEqual(response.json()['current']['title'], 'Changed elsewhere')

    def test_save_with_force_overwrites(self):
        note = Note.objects.create(owner=self.user, title='Orig')
        url = reverse('api-note', args=[note.id])
        response = self.send(
            'put', url, {'title': 'Mine', 'body': 'Mine', 'updated_at': 'stale', 'force': True}
        )
        self.assertEqual(response.status_code, 200)
        note.refresh_from_db()
        self.assertEqual(note.title, 'Mine')

    def test_blank_title_becomes_untitled(self):
        note = Note.objects.create(owner=self.user)
        url = reverse('api-note', args=[note.id])
        stamp = self.client.get(url).json()['updated_at']
        self.send('put', url, {'title': '   ', 'body': '', 'updated_at': stamp})
        note.refresh_from_db()
        self.assertEqual(note.title, 'Untitled')

    def test_delete_note(self):
        note = Note.objects.create(owner=self.user)
        response = self.client.delete(reverse('api-note', args=[note.id]))
        self.assertEqual(response.status_code, 204)
        self.assertFalse(Note.objects.exists())


class InputValidationTests(ApiTestCase):
    def raw_post(self, name, body):
        return self.client.post(reverse(name), data=body, content_type='application/json')

    def test_non_uuid_parent_or_folder_is_bad_request(self):
        for bad in ('nope', ['a'], {'a': 1}, 5, True):
            response = self.send('post', reverse('api-folders'), {'name': 'X', 'parent': bad})
            self.assertEqual(response.status_code, 400, bad)
            response = self.send('post', reverse('api-notes'), {'folder': bad})
            self.assertEqual(response.status_code, 400, bad)
        self.assertEqual(Folder.objects.count(), 0)
        self.assertEqual(Note.objects.count(), 0)

    def test_malformed_and_deeply_nested_json_is_bad_request(self):
        for name in ('api-folders', 'api-notes'):
            self.assertEqual(self.raw_post(name, '{not json').status_code, 400)
            self.assertEqual(self.raw_post(name, '[1, 2]').status_code, 400)
            self.assertEqual(self.raw_post(name, '[' * 100000 + ']' * 100000).status_code, 400)
            self.assertEqual(self.raw_post(name, '{"a":' * 100000 + '1' + '}' * 100000).status_code, 400)

    def test_folder_name_must_be_a_string(self):
        for bad in (None, 5, ['a'], {'a': 1}, True):
            response = self.send('post', reverse('api-folders'), {'name': bad})
            self.assertEqual(response.status_code, 400, bad)
        folder = Folder.objects.create(owner=self.user, name='Old')
        response = self.send('patch', reverse('api-folder', args=[folder.id]), {'name': {'a': 1}})
        self.assertEqual(response.status_code, 400)
        folder.refresh_from_db()
        self.assertEqual(folder.name, 'Old')

    def test_folder_name_length_is_limited(self):
        response = self.send('post', reverse('api-folders'), {'name': 'x' * 256})
        self.assertEqual(response.status_code, 400)
        response = self.send('post', reverse('api-folders'), {'name': 'x' * 255})
        self.assertEqual(response.status_code, 201)
        folder = Folder.objects.get()
        response = self.send('patch', reverse('api-folder', args=[folder.id]), {'name': 'y' * 256})
        self.assertEqual(response.status_code, 400)

    def test_note_fields_must_be_strings(self):
        note = Note.objects.create(owner=self.user, title='T', body='keep')
        url = reverse('api-note', args=[note.id])
        stamp = self.client.get(url).json()['updated_at']
        for payload in (
            {'title': {'a': 1}, 'body': 'x'},
            {'title': 5, 'body': 'x'},
            {'title': 'x', 'body': None},
            {'title': 'x', 'body': ['a']},
            {'title': None, 'body': 'x'},
        ):
            response = self.send('put', url, {**payload, 'updated_at': stamp})
            self.assertEqual(response.status_code, 400, payload)
        note.refresh_from_db()
        self.assertEqual((note.title, note.body), ('T', 'keep'))

    def test_note_title_length_is_limited(self):
        note = Note.objects.create(owner=self.user, title='T')
        url = reverse('api-note', args=[note.id])
        stamp = self.client.get(url).json()['updated_at']
        response = self.send('put', url, {'title': 'x' * 256, 'body': '', 'updated_at': stamp})
        self.assertEqual(response.status_code, 400)
        response = self.send('put', url, {'title': 'x' * 255, 'body': '', 'updated_at': stamp})
        self.assertEqual(response.status_code, 200)

    def test_unknown_uuid_parent_is_still_not_found(self):
        response = self.send(
            'post', reverse('api-folders'), {'name': 'X', 'parent': '00000000-0000-0000-0000-000000000000'}
        )
        self.assertEqual(response.status_code, 404)


class ModelIntegrityTests(ApiTestCase):
    def test_folder_cannot_be_its_own_parent(self):
        folder = Folder.objects.create(owner=self.user, name='A')
        folder.parent = folder
        with self.assertRaises(ValidationError):
            folder.save()
        folder.refresh_from_db()
        self.assertIsNone(folder.parent)

    def test_folder_cannot_be_moved_into_its_own_subtree(self):
        a = Folder.objects.create(owner=self.user, name='A')
        b = Folder.objects.create(owner=self.user, name='B', parent=a)
        c = Folder.objects.create(owner=self.user, name='C', parent=b)
        a.parent = c
        with self.assertRaises(ValidationError):
            a.save()

    def test_folder_parent_must_have_same_owner(self):
        foreign = Folder.objects.create(owner=self.other, name='X')
        with self.assertRaises(ValidationError):
            Folder.objects.create(owner=self.user, name='A', parent=foreign)

    def test_note_folder_must_have_same_owner(self):
        foreign = Folder.objects.create(owner=self.other, name='X')
        with self.assertRaises(ValidationError):
            Note.objects.create(owner=self.user, folder=foreign)

    def test_valid_nesting_and_root_items_still_save(self):
        a = Folder.objects.create(owner=self.user, name='A')
        Folder.objects.create(owner=self.user, name='B', parent=a)
        Note.objects.create(owner=self.user, folder=a)
        Note.objects.create(owner=self.user)
        self.assertEqual(Folder.objects.count(), 2)
        self.assertEqual(Note.objects.count(), 2)

    def test_admin_form_rejects_cycle_and_cross_owner_links(self):
        admin_user = User.objects.create_superuser('root', password='pw')
        self.client.login(username='root', password='pw')
        a = Folder.objects.create(owner=self.user, name='A')
        url = reverse('admin:notes_folder_change', args=[a.pk])
        response = self.client.post(
            url, {'owner': self.user.pk, 'parent': a.pk, 'name': 'A'}
        )
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, 'errornote')
        a.refresh_from_db()
        self.assertIsNone(a.parent)

        foreign = Folder.objects.create(owner=self.other, name='X')
        response = self.client.post(
            url, {'owner': self.user.pk, 'parent': foreign.pk, 'name': 'A'}
        )
        self.assertEqual(response.status_code, 200)
        a.refresh_from_db()
        self.assertIsNone(a.parent)

    def test_folder_detail_does_not_hang_on_existing_cycle(self):
        a = Folder.objects.create(owner=self.user, name='A')
        b = Folder.objects.create(owner=self.user, name='B', parent=a)
        Folder.objects.filter(pk=a.pk).update(parent=b)
        response = self.client.get(reverse('api-folder', args=[a.pk]))
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json()['folder_count'], 1)

    def test_folder_counts_ignore_other_owners_items(self):
        a = Folder.objects.create(owner=self.user, name='A')
        foreign = Folder.objects.create(owner=self.other, name='X')
        Folder.objects.filter(pk=foreign.pk).update(parent=a)
        Note.objects.create(owner=self.other, title='Theirs')
        Note.objects.filter(title='Theirs').update(folder=a)
        data = self.client.get(reverse('api-folder', args=[a.pk])).json()
        self.assertEqual(data['folder_count'], 0)
        self.assertEqual(data['note_count'], 0)


MOVE_URL = '/api/move/'
DELETE_URL = '/api/delete/'


class BulkApiTestCase(ApiTestCase):
    def item(self, kind, obj):
        return {'type': kind, 'id': str(obj.id)}

    def move(self, items, target):
        return self.send('post', MOVE_URL, {'items': items, 'target': target and str(target.id)})

    def delete(self, items):
        return self.send('post', DELETE_URL, {'items': items})

    def raw_post(self, url, body):
        return self.client.post(url, data=body, content_type='application/json')


class BulkMoveTests(BulkApiTestCase):
    def test_move_note_into_folder(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N')
        response = self.move([self.item('note', note)], folder)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 0, 'notes': 1}})
        note.refresh_from_db()
        self.assertEqual(note.folder, folder)

    def test_move_note_to_root(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N', folder=folder)
        response = self.move([self.item('note', note)], None)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 0, 'notes': 1}})
        note.refresh_from_db()
        self.assertIsNone(note.folder)

    def test_move_folder_into_folder(self):
        target = Folder.objects.create(owner=self.user, name='Target')
        folder = Folder.objects.create(owner=self.user, name='Moving')
        response = self.move([self.item('folder', folder)], target)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 1, 'notes': 0}})
        folder.refresh_from_db()
        self.assertEqual(folder.parent, target)

    def test_move_nested_folder_to_root(self):
        outer = Folder.objects.create(owner=self.user, name='Outer')
        inner = Folder.objects.create(owner=self.user, name='Inner', parent=outer)
        response = self.move([self.item('folder', inner)], None)
        self.assertEqual(response.status_code, 200)
        inner.refresh_from_db()
        self.assertIsNone(inner.parent)

    def test_move_many_items_at_once(self):
        target = Folder.objects.create(owner=self.user, name='Target')
        notes = [Note.objects.create(owner=self.user, title=f'N{i}') for i in range(3)]
        folder = Folder.objects.create(owner=self.user, name='Other')
        items = [self.item('note', n) for n in notes] + [self.item('folder', folder)]
        response = self.move(items, target)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 1, 'notes': 3}})
        self.assertEqual(Note.objects.filter(folder=target).count(), 3)
        folder.refresh_from_db()
        self.assertEqual(folder.parent, target)

    def test_item_already_in_target_is_a_no_op_but_ok(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N', folder=folder)
        child = Folder.objects.create(owner=self.user, name='C', parent=folder)
        response = self.move([self.item('note', note), self.item('folder', child)], folder)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 0, 'notes': 0}})

    def test_root_item_moved_to_root_is_a_no_op_but_ok(self):
        note = Note.objects.create(owner=self.user, title='N')
        response = self.move([self.item('note', note)], None)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 0, 'notes': 0}})

    def test_folder_cannot_be_moved_into_itself(self):
        folder = Folder.objects.create(owner=self.user, name='A')
        note = Note.objects.create(owner=self.user, title='N')
        response = self.move([self.item('note', note), self.item('folder', folder)], folder)
        self.assertEqual(response.status_code, 400)
        folder.refresh_from_db()
        note.refresh_from_db()
        self.assertIsNone(folder.parent)
        self.assertIsNone(note.folder)

    def test_folder_cannot_be_moved_into_own_descendant(self):
        a = Folder.objects.create(owner=self.user, name='A')
        b = Folder.objects.create(owner=self.user, name='B', parent=a)
        c = Folder.objects.create(owner=self.user, name='C', parent=b)
        response = self.move([self.item('folder', a)], c)
        self.assertEqual(response.status_code, 400)
        a.refresh_from_db()
        self.assertIsNone(a.parent)
        self.assertEqual(Folder.objects.get(pk=b.pk).parent, a)

    def test_descendant_move_rejects_whole_batch(self):
        a = Folder.objects.create(owner=self.user, name='A')
        b = Folder.objects.create(owner=self.user, name='B', parent=a)
        note = Note.objects.create(owner=self.user, title='N')
        response = self.move([self.item('note', note), self.item('folder', a)], b)
        self.assertEqual(response.status_code, 400)
        note.refresh_from_db()
        self.assertIsNone(note.folder)
        self.assertIsNone(Folder.objects.get(pk=a.pk).parent)

    def test_items_nested_in_selected_folder_are_ignored(self):
        target = Folder.objects.create(owner=self.user, name='Target')
        outer = Folder.objects.create(owner=self.user, name='Outer')
        inner = Folder.objects.create(owner=self.user, name='Inner', parent=outer)
        note = Note.objects.create(owner=self.user, title='N', folder=outer)
        items = [self.item('folder', outer), self.item('folder', inner), self.item('note', note)]
        response = self.move(items, target)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 1, 'notes': 0}})
        outer.refresh_from_db()
        inner.refresh_from_db()
        note.refresh_from_db()
        self.assertEqual(outer.parent, target)
        self.assertEqual(inner.parent, outer)
        self.assertEqual(note.folder, outer)

    def test_moving_note_does_not_change_updated_at(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N', body='keep')
        before = Note.objects.get(pk=note.pk).updated_at
        response = self.move([self.item('note', note)], folder)
        self.assertEqual(response.status_code, 200)
        after = Note.objects.get(pk=note.pk)
        self.assertEqual(after.folder, folder)
        self.assertEqual(after.updated_at, before)
        self.assertEqual(after.body, 'keep')

    def test_names_need_not_be_unique(self):
        first = Folder.objects.create(owner=self.user, name='Same')
        second = Folder.objects.create(owner=self.user, name='Same')
        response = self.move([self.item('folder', second)], first)
        self.assertEqual(response.status_code, 200)
        second.refresh_from_db()
        self.assertEqual(second.parent, first)

    def test_duplicate_ids_are_counted_once(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N')
        response = self.move([self.item('note', note)] * 3, folder)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 0, 'notes': 1}})

    def test_move_requires_login(self):
        self.client.logout()
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N')
        response = self.move([self.item('note', note)], folder)
        self.assertEqual(response.status_code, 401)
        note.refresh_from_db()
        self.assertIsNone(note.folder)

    def test_move_enforces_csrf(self):
        csrf_client = self.client_class(enforce_csrf_checks=True)
        csrf_client.login(username='alice', password='pw')
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N')
        response = csrf_client.post(
            MOVE_URL,
            data=json.dumps({'items': [self.item('note', note)], 'target': str(folder.id)}),
            content_type='application/json',
        )
        self.assertEqual(response.status_code, 403)
        note.refresh_from_db()
        self.assertIsNone(note.folder)

    def test_move_malformed_input_is_bad_request_and_changes_nothing(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N')
        valid = self.item('note', note)
        bad_bodies = [
            {'items': {'a': 1}, 'target': None},
            {'items': 'x', 'target': None},
            {'items': None, 'target': None},
            {'items': 5, 'target': None},
            {'target': None},
            {'items': [], 'target': None},
            {'items': ['note'], 'target': None},
            {'items': [None], 'target': None},
            {'items': [['x']], 'target': None},
            {'items': [{'id': str(note.id)}], 'target': None},
            {'items': [{'type': 'note'}], 'target': None},
            {'items': [{'type': 'Folder', 'id': str(folder.id)}], 'target': None},
            {'items': [{'type': 'file', 'id': str(note.id)}], 'target': None},
            {'items': [{'type': None, 'id': str(note.id)}], 'target': None},
            {'items': [{'type': 'note', 'id': 'nope'}], 'target': None},
            {'items': [{'type': 'note', 'id': 5}], 'target': None},
            {'items': [{'type': 'note', 'id': None}], 'target': None},
            {'items': [valid], 'target': 'nope'},
            {'items': [valid], 'target': 5},
            {'items': [valid], 'target': []},
            {'items': [valid], 'target': {}},
            {'items': [valid]},
            {'items': [valid, {'type': 'note', 'id': 'nope'}], 'target': str(folder.id)},
        ]
        for body in bad_bodies:
            with self.subTest(body=body):
                response = self.send('post', MOVE_URL, body)
                self.assertEqual(response.status_code, 400)
        self.assertEqual(self.raw_post(MOVE_URL, '{not json').status_code, 400)
        self.assertEqual(self.raw_post(MOVE_URL, '[1, 2]').status_code, 400)
        note.refresh_from_db()
        self.assertIsNone(note.folder)

    def test_move_more_than_1000_items_is_bad_request(self):
        items = [{'type': 'note', 'id': str(uuid.uuid4())} for _ in range(1001)]
        response = self.move(items, None)
        self.assertEqual(response.status_code, 400)

    def test_move_1000_items_is_accepted_up_to_the_limit(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        notes = Note.objects.bulk_create([Note(owner=self.user, title=f'N{i}') for i in range(1000)])
        items = [self.item('note', note) for note in notes]
        response = self.move(items, folder)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 0, 'notes': 1000}})

    def test_move_foreign_item_is_not_found_and_nothing_moves(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        own = Note.objects.create(owner=self.user, title='Mine')
        theirs = Note.objects.create(owner=self.other, title='Theirs')
        response = self.move([self.item('note', own), self.item('note', theirs)], folder)
        self.assertEqual(response.status_code, 404)
        own.refresh_from_db()
        theirs.refresh_from_db()
        self.assertIsNone(own.folder)
        self.assertIsNone(theirs.folder)

    def test_move_foreign_folder_is_not_found(self):
        foreign = Folder.objects.create(owner=self.other, name='X')
        self.assertEqual(self.move([{'type': 'folder', 'id': str(foreign.id)}], None).status_code, 404)
        foreign.refresh_from_db()
        self.assertIsNone(foreign.parent)

    def test_move_missing_item_is_not_found(self):
        folder = Folder.objects.create(owner=self.user, name='F')
        note = Note.objects.create(owner=self.user, title='N')
        missing = {'type': 'note', 'id': str(uuid.uuid4())}
        response = self.move([self.item('note', note), missing], folder)
        self.assertEqual(response.status_code, 404)
        note.refresh_from_db()
        self.assertIsNone(note.folder)

    def test_move_into_foreign_target_is_not_found(self):
        foreign = Folder.objects.create(owner=self.other, name='X')
        note = Note.objects.create(owner=self.user, title='N')
        response = self.move([self.item('note', note)], foreign)
        self.assertEqual(response.status_code, 404)
        note.refresh_from_db()
        self.assertIsNone(note.folder)

    def test_move_into_missing_target_is_not_found(self):
        note = Note.objects.create(owner=self.user, title='N')
        response = self.send(
            'post', MOVE_URL, {'items': [self.item('note', note)], 'target': str(uuid.uuid4())}
        )
        self.assertEqual(response.status_code, 404)
        note.refresh_from_db()
        self.assertIsNone(note.folder)

    def test_validation_runs_before_not_found(self):
        foreign = Note.objects.create(owner=self.other, title='Theirs')
        response = self.send(
            'post', MOVE_URL, {'items': [{'type': 'bogus', 'id': str(foreign.id)}], 'target': None}
        )
        self.assertEqual(response.status_code, 400)
        response = self.send(
            'post', MOVE_URL, {'items': [self.item('note', foreign)], 'target': 'nope'}
        )
        self.assertEqual(response.status_code, 400)


class BulkDeleteTests(BulkApiTestCase):
    def test_delete_selected_notes_and_folders_mixed(self):
        n1 = Note.objects.create(owner=self.user, title='N1')
        n2 = Note.objects.create(owner=self.user, title='N2')
        folder = Folder.objects.create(owner=self.user, name='F')
        Note.objects.create(owner=self.user, title='Inside', folder=folder)
        keep = Note.objects.create(owner=self.user, title='Keep')
        items = [self.item('note', n1), self.item('note', n2), self.item('folder', folder)]
        response = self.delete(items)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'deleted': {'folders': 1, 'notes': 2}})
        self.assertFalse(Note.objects.filter(pk__in=[n1.pk, n2.pk]).exists())
        self.assertFalse(Folder.objects.filter(pk=folder.pk).exists())
        self.assertEqual(list(Note.objects.values_list('pk', flat=True)), [keep.pk])

    def test_delete_folder_cascades_to_contents(self):
        outer = Folder.objects.create(owner=self.user, name='Outer')
        inner = Folder.objects.create(owner=self.user, name='Inner', parent=outer)
        Note.objects.create(owner=self.user, title='A', folder=outer)
        Note.objects.create(owner=self.user, title='B', folder=inner)
        response = self.delete([self.item('folder', outer)])
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json()['deleted']['folders'], 1)
        self.assertEqual(Folder.objects.count(), 0)
        self.assertEqual(Note.objects.count(), 0)

    def test_items_nested_in_selected_folder_are_ignored_on_delete(self):
        outer = Folder.objects.create(owner=self.user, name='Outer')
        inner = Folder.objects.create(owner=self.user, name='Inner', parent=outer)
        note = Note.objects.create(owner=self.user, title='N', folder=outer)
        items = [self.item('folder', outer), self.item('folder', inner), self.item('note', note)]
        response = self.delete(items)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'deleted': {'folders': 1, 'notes': 0}})
        self.assertEqual(Folder.objects.count(), 0)
        self.assertEqual(Note.objects.count(), 0)

    def test_delete_only_notes(self):
        n1 = Note.objects.create(owner=self.user, title='N1')
        n2 = Note.objects.create(owner=self.user, title='N2')
        response = self.delete([self.item('note', n1), self.item('note', n2)])
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'deleted': {'folders': 0, 'notes': 2}})
        self.assertFalse(Note.objects.exists())

    def test_duplicate_ids_are_counted_once_on_delete(self):
        note = Note.objects.create(owner=self.user, title='N')
        response = self.delete([self.item('note', note)] * 2)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'deleted': {'folders': 0, 'notes': 1}})

    def test_delete_requires_login(self):
        self.client.logout()
        note = Note.objects.create(owner=self.user, title='N')
        response = self.delete([self.item('note', note)])
        self.assertEqual(response.status_code, 401)
        self.assertTrue(Note.objects.filter(pk=note.pk).exists())

    def test_delete_enforces_csrf(self):
        csrf_client = self.client_class(enforce_csrf_checks=True)
        csrf_client.login(username='alice', password='pw')
        note = Note.objects.create(owner=self.user, title='N')
        response = csrf_client.post(
            DELETE_URL,
            data=json.dumps({'items': [self.item('note', note)]}),
            content_type='application/json',
        )
        self.assertEqual(response.status_code, 403)
        self.assertTrue(Note.objects.filter(pk=note.pk).exists())

    def test_delete_malformed_input_is_bad_request_and_changes_nothing(self):
        note = Note.objects.create(owner=self.user, title='N')
        valid = self.item('note', note)
        bad_bodies = [
            {'items': {'a': 1}},
            {'items': 'x'},
            {'items': None},
            {},
            {'items': []},
            {'items': ['note']},
            {'items': [None]},
            {'items': [{'id': str(note.id)}]},
            {'items': [{'type': 'note'}]},
            {'items': [{'type': 'Note', 'id': str(note.id)}]},
            {'items': [{'type': 'file', 'id': str(note.id)}]},
            {'items': [{'type': 'note', 'id': 'nope'}]},
            {'items': [{'type': 'note', 'id': 5}]},
            {'items': [valid, {'type': 'note', 'id': 'nope'}]},
        ]
        for body in bad_bodies:
            with self.subTest(body=body):
                response = self.send('post', DELETE_URL, body)
                self.assertEqual(response.status_code, 400)
        self.assertEqual(self.raw_post(DELETE_URL, '{not json').status_code, 400)
        self.assertEqual(self.raw_post(DELETE_URL, '[1, 2]').status_code, 400)
        self.assertTrue(Note.objects.filter(pk=note.pk).exists())

    def test_delete_more_than_1000_items_is_bad_request(self):
        items = [{'type': 'note', 'id': str(uuid.uuid4())} for _ in range(1001)]
        self.assertEqual(self.delete(items).status_code, 400)

    def test_delete_foreign_item_is_not_found_and_nothing_is_deleted(self):
        own = Note.objects.create(owner=self.user, title='Mine')
        theirs = Note.objects.create(owner=self.other, title='Theirs')
        response = self.delete([self.item('note', own), self.item('note', theirs)])
        self.assertEqual(response.status_code, 404)
        self.assertTrue(Note.objects.filter(pk=own.pk).exists())
        self.assertTrue(Note.objects.filter(pk=theirs.pk).exists())

    def test_delete_foreign_folder_is_not_found(self):
        foreign = Folder.objects.create(owner=self.other, name='X')
        Note.objects.create(owner=self.other, title='Theirs', folder=foreign)
        response = self.delete([self.item('folder', foreign)])
        self.assertEqual(response.status_code, 404)
        self.assertTrue(Folder.objects.filter(pk=foreign.pk).exists())
        self.assertEqual(Note.objects.filter(owner=self.other).count(), 1)

    def test_delete_missing_item_is_not_found(self):
        own = Note.objects.create(owner=self.user, title='Mine')
        missing = {'type': 'folder', 'id': str(uuid.uuid4())}
        response = self.delete([self.item('note', own), missing])
        self.assertEqual(response.status_code, 404)
        self.assertTrue(Note.objects.filter(pk=own.pk).exists())

    def test_delete_validation_runs_before_not_found(self):
        foreign = Note.objects.create(owner=self.other, title='Theirs')
        response = self.delete([{'type': 'bogus', 'id': str(foreign.id)}])
        self.assertEqual(response.status_code, 400)
        self.assertTrue(Note.objects.filter(pk=foreign.pk).exists())


class DeepTreeApiTestCase(BulkApiTestCase):
    def build_chain(self, length, owner=None):
        """Create `length` nested folders with bulk_create (Folder.save is skipped)."""
        owner = owner or self.user
        folders = []
        parent_id = None
        for i in range(length):
            folder = Folder(id=uuid.uuid4(), owner=owner, name=f'Level{i}', parent_id=parent_id)
            folders.append(folder)
            parent_id = folder.id
        return Folder.objects.bulk_create(folders)

    def snapshot(self):
        return dict(Folder.objects.filter(owner=self.user).values_list('pk', 'parent_id'))

    def note_snapshot(self):
        return dict(Note.objects.filter(owner=self.user).values_list('pk', 'folder_id'))


class BulkMoveQueryCountTests(DeepTreeApiTestCase):
    def test_bulk_move_query_count_independent_of_items_and_depth(self):
        from django.db import connection
        from django.test.utils import CaptureQueriesContext

        chain = self.build_chain(40)
        target = chain[-1]
        folders = [Folder.objects.create(owner=self.user, name=f'F{i}') for i in range(50)]
        notes = [Note.objects.create(owner=self.user, title=f'N{i}') for i in range(50)]
        items = [self.item('folder', f) for f in folders] + [self.item('note', n) for n in notes]

        with CaptureQueriesContext(connection) as ctx:
            response = self.move(items, target)

        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'moved': {'folders': 50, 'notes': 50}})
        self.assertLessEqual(len(ctx), 12, f'{len(ctx)} queries:\n' + '\n'.join(q['sql'] for q in ctx.captured_queries))
        self.assertEqual(Folder.objects.filter(parent=target).count(), 50)
        self.assertEqual(Note.objects.filter(folder=target).count(), 50)


class FolderDepthLimitTests(DeepTreeApiTestCase):
    def test_max_depth_constant_is_64(self):
        from . import views
        self.assertEqual(views.MAX_FOLDER_DEPTH, 64)

    def test_move_to_target_resulting_in_depth_64_is_ok(self):
        chain = self.build_chain(63)  # deepest folder has depth 63
        folder = Folder.objects.create(owner=self.user, name='Top')
        response = self.move([self.item('folder', folder)], chain[-1])
        self.assertEqual(response.status_code, 200)
        folder.refresh_from_db()
        self.assertEqual(folder.parent_id, chain[-1].id)

    def test_move_to_target_resulting_in_depth_65_is_rejected(self):
        chain = self.build_chain(64)  # deepest folder has depth 64
        folder = Folder.objects.create(owner=self.user, name='Top')
        before = self.snapshot()
        response = self.move([self.item('folder', folder)], chain[-1])
        self.assertEqual(response.status_code, 400)
        self.assertEqual(self.snapshot(), before)

    def test_moving_subtree_that_exceeds_depth_is_rejected_whole_batch(self):
        chain = self.build_chain(60)  # deepest depth 60
        subtree = self.build_chain(5)  # subtree height 5 -> under depth 60 the bottom lands at 65
        note = Note.objects.create(owner=self.user, title='N')
        before_folders = self.snapshot()
        before_notes = self.note_snapshot()
        response = self.move([self.item('folder', subtree[0]), self.item('note', note)], chain[-1])
        self.assertEqual(response.status_code, 400)
        self.assertEqual(self.snapshot(), before_folders)
        self.assertEqual(self.note_snapshot(), before_notes)

    def test_moving_subtree_landing_exactly_at_64_is_ok(self):
        chain = self.build_chain(59)  # deepest depth 59 -> subtree bottom lands at 64
        subtree = self.build_chain(5)
        response = self.move([self.item('folder', subtree[0])], chain[-1])
        self.assertEqual(response.status_code, 200)
        subtree[0].refresh_from_db()
        self.assertEqual(subtree[0].parent_id, chain[-1].id)

    def test_create_folder_at_depth_64_is_ok(self):
        chain = self.build_chain(63)
        response = self.send('post', reverse('api-folders'), {'name': 'Deep', 'parent': str(chain[-1].id)})
        self.assertEqual(response.status_code, 201)

    def test_create_folder_beyond_depth_64_is_rejected(self):
        chain = self.build_chain(64)
        before = self.snapshot()
        response = self.send('post', reverse('api-folders'), {'name': 'TooDeep', 'parent': str(chain[-1].id)})
        self.assertEqual(response.status_code, 400)
        self.assertEqual(self.snapshot(), before)
        self.assertFalse(Folder.objects.filter(name='TooDeep').exists())

    def test_rename_deep_folder_still_works(self):
        chain = self.build_chain(64)
        url = reverse('api-folder', args=[chain[-1].id])
        response = self.send('patch', url, {'name': 'Renamed'})
        self.assertEqual(response.status_code, 200)
        chain[-1].refresh_from_db()
        self.assertEqual(chain[-1].name, 'Renamed')


class DeepCycleTests(DeepTreeApiTestCase):
    def test_moving_top_of_deep_chain_into_deepest_descendant_is_rejected(self):
        chain = self.build_chain(60)
        before = self.snapshot()
        response = self.move([self.item('folder', chain[0])], chain[-1])
        self.assertEqual(response.status_code, 400)
        self.assertEqual(self.snapshot(), before)
