import json

from django.contrib.auth import get_user_model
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
