---
id: rest-api-design
name: Clean API design
description: Predictable JSON endpoints with status codes, validation and pagination
stages: backend
auto: true
priority: 5
triggers: api, rest, endpoint, json, crud, backend, webhook, integration
version: 1.0
group: Build
icon: plug
---
Name endpoints after resources (GET /items, POST /items, GET /items/{id}, PATCH /items/{id}, DELETE /items/{id}) and return JSON with one consistent shape: {"data": ...} on success and {"error": {"code": "...", "message": "..."}} on failure.
Use correct status codes (200, 201, 204, 400, 401, 403, 404, 409, 422, 429). Validate input on the server, whitelist fields instead of passing the request body through, paginate lists (limit, offset or cursor, with a hard maximum) and make repeated DELETE and PUT calls safe.
Document each endpoint in a short table: method, path, input, output, errors.
