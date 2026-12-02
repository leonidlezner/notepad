import json
import uuid
from functools import wraps

from django.contrib.auth.decorators import login_required
from django.core.exceptions import ValidationError as DjangoValidationError
from django.db import transaction
from django.http import Http404, HttpResponse, JsonResponse
from django.shortcuts import get_object_or_404, render
from django.views.decorators.http import require_http_methods

from .models import MAX_FOLDER_DEPTH, Folder, Note


def api_login_required(view):
    @wraps(view)
    def wrapper(request, *args, **kwargs):
        if not request.user.is_authenticated:
            return JsonResponse({'error': 'authentication required'}, status=401)
        return view(request, *args, **kwargs)

    return wrapper


def read_json(request):
    if not request.body:
        return {}
    try:
        data = json.loads(request.body)
    except (ValueError, RecursionError):
        return None
    return data if isinstance(data, dict) else None


MAX_LENGTH = 255


class ValidationFailed(Exception):
    pass


def clean_text(data, key, max_length=None):
    value = data.get(key, '')
    if not isinstance(value, str):
        raise ValidationFailed(f'{key} must be a string')
    if max_length is not None:
        value = value.strip()
        if len(value) > max_length:
            raise ValidationFailed(f'{key} must be at most {max_length} characters')
    return value


def clean_uuid(data, key):
    value = data.get(key)
    if value in (None, ''):
        return None
    try:
        if isinstance(value, str):
            return uuid.UUID(value)
    except ValueError:
        pass
    raise ValidationFailed(f'{key} must be a valid id')


def validated(view):
    @wraps(view)
    def wrapper(request, *args, **kwargs):
        try:
            return view(request, *args, **kwargs)
        except ValidationFailed as error:
            return bad_request(str(error))
        except DjangoValidationError as error:
            return bad_request('; '.join(error.messages))

    return wrapper


def bad_request(message):
    return JsonResponse({'error': message}, status=400)


def folder_json(folder):
    return {'id': str(folder.id), 'name': folder.name, 'parent': str(folder.parent_id) if folder.parent_id else None}


def note_summary_json(note):
    return {'id': str(note.id), 'title': note.title, 'folder': str(note.folder_id) if note.folder_id else None}


def note_json(note):
    return {**note_summary_json(note), 'body': note.body, 'updated_at': note.updated_at.isoformat()}


def own_folder_or_404(user, folder_id):
    return get_object_or_404(Folder, id=folder_id, owner=user)


def count_contents(folder):
    folders = 0
    notes = 0
    seen = {folder.pk}
    stack = [folder]
    while stack:
        current = stack.pop()
        notes += current.notes.filter(owner=folder.owner).count()
        for child in current.children.filter(owner=folder.owner):
            if child.pk not in seen:
                seen.add(child.pk)
                folders += 1
                stack.append(child)
    return folders, notes


@login_required
def index(request):
    return render(request, 'notes/index.html')


@api_login_required
def tree(request):
    folders = Folder.objects.filter(owner=request.user)
    notes = Note.objects.filter(owner=request.user)
    return JsonResponse(
        {'folders': [folder_json(f) for f in folders], 'notes': [note_summary_json(n) for n in notes]}
    )


@api_login_required
@require_http_methods(['POST'])
@validated
def folder_list(request):
    data = read_json(request)
    if data is None:
        return bad_request('invalid JSON')
    name = clean_text(data, 'name', MAX_LENGTH)
    if not name:
        return bad_request('name is required')
    parent_id = clean_uuid(data, 'parent')
    parent = own_folder_or_404(request.user, parent_id) if parent_id else None
    folder = Folder.objects.create(owner=request.user, parent=parent, name=name)
    return JsonResponse(folder_json(folder), status=201)


@api_login_required
@require_http_methods(['GET', 'PATCH', 'DELETE'])
@validated
def folder_detail(request, folder_id):
    folder = own_folder_or_404(request.user, folder_id)
    if request.method == 'DELETE':
        folder.delete()
        return HttpResponse(status=204)
    if request.method == 'PATCH':
        data = read_json(request)
        if data is None:
            return bad_request('invalid JSON')
        name = clean_text(data, 'name', MAX_LENGTH)
        if not name:
            return bad_request('name is required')
        folder.name = name
        folder.save()
    folder_count, note_count = count_contents(folder)
    return JsonResponse({**folder_json(folder), 'folder_count': folder_count, 'note_count': note_count})


@api_login_required
@require_http_methods(['POST'])
@validated
def note_list(request):
    data = read_json(request)
    if data is None:
        return bad_request('invalid JSON')
    folder_id = clean_uuid(data, 'folder')
    folder = own_folder_or_404(request.user, folder_id) if folder_id else None
    note = Note.objects.create(owner=request.user, folder=folder)
    return JsonResponse(note_json(note), status=201)


@api_login_required
@require_http_methods(['GET', 'PUT', 'DELETE'])
@validated
def note_detail(request, note_id):
    note = get_object_or_404(Note, id=note_id, owner=request.user)
    if request.method == 'DELETE':
        note.delete()
        return HttpResponse(status=204)
    if request.method == 'PUT':
        data = read_json(request)
        if data is None:
            return bad_request('invalid JSON')
        title = clean_text(data, 'title', MAX_LENGTH)
        body = clean_text(data, 'body')
        if not data.get('force') and data.get('updated_at') != note.updated_at.isoformat():
            return JsonResponse({'error': 'note changed on the server', 'current': note_json(note)}, status=409)
        note.title = title or 'Untitled'
        note.body = body
        note.save()
    return JsonResponse(note_json(note))


MAX_BULK_ITEMS = 1000


def parse_items(data):
    items = data.get('items')
    if not isinstance(items, list) or not items or len(items) > MAX_BULK_ITEMS:
        raise ValidationFailed(f'items must be a list of 1 to {MAX_BULK_ITEMS} entries')
    folder_ids = set()
    note_ids = set()
    for item in items:
        if not isinstance(item, dict) or item.get('type') not in ('folder', 'note'):
            raise ValidationFailed('each item needs a type of folder or note')
        value = item.get('id')
        try:
            item_id = uuid.UUID(value) if isinstance(value, str) else None
        except ValueError:
            item_id = None
        if item_id is None:
            raise ValidationFailed('each item needs a valid id')
        (folder_ids if item['type'] == 'folder' else note_ids).add(item_id)
    return folder_ids, note_ids


def resolve_selection(user, folder_ids, note_ids):
    """Return the owned folders and notes, minus those inside another selected folder."""
    owned = {folder.id: folder for folder in Folder.objects.filter(owner=user)}
    notes = {note.id: note for note in Note.objects.filter(owner=user, id__in=note_ids)}
    if not folder_ids <= owned.keys() or not note_ids <= notes.keys():
        raise Http404

    def inside_selected(folder_id):
        seen = set()
        while folder_id is not None and folder_id not in seen:
            if folder_id in folder_ids:
                return True
            seen.add(folder_id)
            folder_id = owned[folder_id].parent_id
        return False

    top_folders = [owned[i] for i in folder_ids if not inside_selected(owned[i].parent_id)]
    top_notes = [n for n in notes.values() if not inside_selected(n.folder_id)]
    return owned, top_folders, top_notes


def check_folder_move(owned, selected_ids, folders, target_id):
    """Raise ValidationFailed if the move would create a cycle or nest folders too deeply."""
    target_depth = 0
    seen = set()
    current = target_id
    while current is not None and current not in seen:
        if current in selected_ids:
            raise ValidationFailed('a folder cannot be moved into itself or its own subfolder')
        seen.add(current)
        target_depth += 1
        current = owned[current].parent_id
    if not folders:
        return
    children = {}
    for folder in owned.values():
        children.setdefault(folder.parent_id, []).append(folder.id)
    for folder in folders:
        height = 0
        level = [folder.id]
        visited = set()
        while level:
            height += 1
            visited.update(level)
            level = [c for i in level for c in children.get(i, []) if c not in visited]
        if target_depth + height > MAX_FOLDER_DEPTH:
            raise ValidationFailed(f'folders can be nested at most {MAX_FOLDER_DEPTH} levels deep')


@api_login_required
@require_http_methods(['POST'])
@validated
def bulk_move(request):
    data = read_json(request)
    if data is None:
        return bad_request('invalid JSON')
    folder_ids, note_ids = parse_items(data)
    if 'target' not in data:
        raise ValidationFailed('target is required')
    target_id = clean_uuid(data, 'target')
    with transaction.atomic():
        owned, folders, notes = resolve_selection(request.user, folder_ids, note_ids)
        if target_id is not None and target_id not in owned:
            raise Http404
        check_folder_move(owned, folder_ids, folders, target_id)
        folders_to_move = [f.id for f in folders if f.parent_id != target_id]
        notes_to_move = [n.id for n in notes if n.folder_id != target_id]
        # Bulk updates skip Folder.save()/clean(): ownership and cycles are checked above, in memory.
        Folder.objects.filter(owner=request.user, id__in=folders_to_move).update(parent_id=target_id)
        Note.objects.filter(owner=request.user, id__in=notes_to_move).update(folder_id=target_id)
        moved_folders, moved_notes = len(folders_to_move), len(notes_to_move)
    return JsonResponse({'moved': {'folders': moved_folders, 'notes': moved_notes}})


@api_login_required
@require_http_methods(['POST'])
@validated
def bulk_delete(request):
    data = read_json(request)
    if data is None:
        return bad_request('invalid JSON')
    folder_ids, note_ids = parse_items(data)
    with transaction.atomic():
        _, folders, notes = resolve_selection(request.user, folder_ids, note_ids)
        for note in notes:
            note.delete()
        for folder in folders:
            folder.delete()
    return JsonResponse({'deleted': {'folders': len(folders), 'notes': len(notes)}})
