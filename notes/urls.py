from django.urls import path

from . import views

urlpatterns = [
    path('', views.index, name='index'),
    path('api/tree/', views.tree, name='api-tree'),
    path('api/folders/', views.folder_list, name='api-folders'),
    path('api/folders/<uuid:folder_id>/', views.folder_detail, name='api-folder'),
    path('api/move/', views.bulk_move, name='api-move'),
    path('api/delete/', views.bulk_delete, name='api-delete'),
    path('api/notes/', views.note_list, name='api-notes'),
    path('api/notes/<uuid:note_id>/', views.note_detail, name='api-note'),
]
