import json
import uuid
from functools import wraps

from django.contrib.auth.decorators import login_required
from django.http import HttpResponse, JsonResponse
from django.shortcuts import get_object_or_404, render
from django.views.decorators.http import require_http_methods

from .models import Folder, Note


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
