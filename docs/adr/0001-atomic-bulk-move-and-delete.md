# 1. Bulk move and delete are single all-or-nothing endpoints

Status: accepted

## Context
The tree supports multi-selection and drag and drop. Moving or deleting several items with one request per item can fail half way and leave a partial result. Cycle checks also belong on the server.

## Decision
`POST /api/move/` and `POST /api/delete/` take a list of `{type, id}` items and run in one database transaction. The server checks ownership (foreign or missing items give 404), refuses cycles (400) and ignores items inside another selected folder. A move does not change `updated_at`, so an open note never gets a false conflict.

## Consequences
The browser asks for one confirmation per delete. The per-item endpoints stay for single actions. Moving by touch or keyboard is not supported yet.
