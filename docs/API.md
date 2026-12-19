# HTTP API

JSON API responses use `{success, message, data}` and validation errors can add an `errors` object. Mutations require a valid session, `X-CSRF-Token`, and the appropriate server-side permission. List endpoints support `page`, `per_page`, `search`, and resource-specific filters.

Core endpoints:

- `/api/teams`, `/api/sub-teams`, `/api/projects`, `/api/tasks`, `/api/users`
- `/api/tasks/{id}/status`, `/owner`, `/members`, `/milestones`, `/dependencies`, `/comments`, `/research`, `/attachments`
- `/api/boards/{scope}/{id}`, `/api/gantt/{scope}/{id}`, `/api/calendar/{scope}/{id}`
- `/api/important-dates`, `/api/projects/{id}/archive`, `/restore`, `/copy`
- `/api/users/replacement/preview`, `/commit`
- `/api/notifications`, `/api/notifications/read-all`, `/api/audit`

See `app/Routes/web.php` and `app/Routes/api.php` for the exact route table.

Deleting `/api/teams/{id}` or `/api/sub-teams/{id}` requires this JSON body and the applicable administrator role.

```json
{"confirmation":"I understand this permanently deletes the data and cannot be undone."}
```

The operation removes projects in that scope, including archived projects. The response reports deleted project, task, and attachment counts and any files still queued for storage cleanup.

## Project transfer

- `GET /api/projects/{id}/export` returns an `application/zip` download to any active approved member.
- `POST /api/projects/import` accepts multipart fields `archive` (the ZIP), `team_id` and optional `sub_team_id`. The caller needs project management access in the selected destination. HTTP 201 returns `data.id` for the newly created project.

Version 1 uses a root `project.json` with `format: "crewweaver-project"` and `version: 1`. Related records reference bundle IDs, and each attachment has a corresponding `files/<attachment-id>` entry. Original attachment names are recorded in the manifest. Archives support up to 128 MiB both compressed and expanded, a manifest up to 4 MiB and up to 10,000 attachments. Destination upload policy applies to each attachment. Non-Docker deployments need PHP's ZIP extension and request limits large enough for the ZIP plus multipart data.

