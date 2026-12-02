import json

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
