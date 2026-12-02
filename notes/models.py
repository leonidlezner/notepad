import uuid

from django.conf import settings
from django.core.exceptions import ValidationError
from django.db import models


MAX_FOLDER_DEPTH = 64


class Folder(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    owner = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name='folders')
    parent = models.ForeignKey('self', null=True, blank=True, on_delete=models.CASCADE, related_name='children')
    name = models.CharField(max_length=255)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ['name', 'created_at']

    def clean(self):
        if self.parent_id is None:
            return
        if self.parent.owner_id != self.owner_id:
            raise ValidationError({'parent': 'The parent folder must belong to the same user.'})
        seen = set()
        ancestor = self.parent
        while ancestor is not None and ancestor.pk not in seen:
            if ancestor.pk == self.pk:
                raise ValidationError({'parent': 'A folder cannot be placed inside itself.'})
            seen.add(ancestor.pk)
            ancestor = ancestor.parent
        if len(seen) + 1 > MAX_FOLDER_DEPTH:
            raise ValidationError({'parent': f'Folders can be nested at most {MAX_FOLDER_DEPTH} levels deep.'})

    def save(self, *args, **kwargs):
        self.clean()
        super().save(*args, **kwargs)

    def __str__(self):
        return self.name


class Note(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    owner = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name='notes')
    folder = models.ForeignKey(Folder, null=True, blank=True, on_delete=models.CASCADE, related_name='notes')
    title = models.CharField(max_length=255, default='Untitled')
    body = models.TextField(blank=True)
    created_at = models.DateTimeField(auto_now_add=True)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        ordering = ['title', 'created_at']

    def clean(self):
        if self.folder_id is not None and self.folder.owner_id != self.owner_id:
            raise ValidationError({'folder': 'The folder must belong to the same user.'})

    def save(self, *args, **kwargs):
        self.clean()
        super().save(*args, **kwargs)

    def __str__(self):
        return self.title
