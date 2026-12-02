import json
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
    except ValueError:
        return None
    return data if isinstance(data, dict) else None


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
    notes = folder.notes.count()
    stack = list(folder.children.all())
    while stack:
        child = stack.pop()
        folders += 1
        notes += child.notes.count()
        stack.extend(child.children.all())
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
def folder_list(request):
    data = read_json(request)
    if data is None:
        return bad_request('invalid JSON')
    name = str(data.get('name', '')).strip()
    if not name:
        return bad_request('name is required')
    parent = own_folder_or_404(request.user, data['parent']) if data.get('parent') else None
    folder = Folder.objects.create(owner=request.user, parent=parent, name=name)
    return JsonResponse(folder_json(folder), status=201)


@api_login_required
@require_http_methods(['GET', 'PATCH', 'DELETE'])
def folder_detail(request, folder_id):
    folder = own_folder_or_404(request.user, folder_id)
    if request.method == 'DELETE':
        folder.delete()
        return HttpResponse(status=204)
    if request.method == 'PATCH':
        data = read_json(request)
        if data is None:
            return bad_request('invalid JSON')
        name = str(data.get('name', '')).strip()
        if not name:
            return bad_request('name is required')
        folder.name = name
        folder.save()
    folder_count, note_count = count_contents(folder)
    return JsonResponse({**folder_json(folder), 'folder_count': folder_count, 'note_count': note_count})


@api_login_required
@require_http_methods(['POST'])
def note_list(request):
    data = read_json(request)
    if data is None:
        return bad_request('invalid JSON')
    folder = own_folder_or_404(request.user, data['folder']) if data.get('folder') else None
    note = Note.objects.create(owner=request.user, folder=folder)
    return JsonResponse(note_json(note), status=201)


@api_login_required
@require_http_methods(['GET', 'PUT', 'DELETE'])
def note_detail(request, note_id):
    note = get_object_or_404(Note, id=note_id, owner=request.user)
    if request.method == 'DELETE':
        note.delete()
        return HttpResponse(status=204)
    if request.method == 'PUT':
        data = read_json(request)
        if data is None:
            return bad_request('invalid JSON')
        if not data.get('force') and data.get('updated_at') != note.updated_at.isoformat():
            return JsonResponse({'error': 'note changed on the server', 'current': note_json(note)}, status=409)
        note.title = str(data.get('title', '')).strip() or 'Untitled'
        note.body = str(data.get('body', ''))
        note.save()
    return JsonResponse(note_json(note))
