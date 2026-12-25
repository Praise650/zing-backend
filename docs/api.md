# Zing API

Base path: `/api/v1`. Requests and responses are JSON. Use HTTPS outside local development.

## Success

A single resource is wrapped in `data`:

```json
{ "data": { "status": "ok" } }
```

Paginated lists use Laravel's `data`, `links` and `meta`.

## Errors

```json
{ "message": "Readable text for the user.", "code": "not_found" }
```

- `message` is safe to show to the user as it is.
- `code` is stable; branch on it, not on `message`.
- `errors` appears only for validation failures, as field name to a list of messages:

```json
{
  "message": "The email field is required.",
  "code": "validation_failed",
  "errors": { "email": ["The email field is required."] }
}
```

| Status | `code` |
|---|---|
| 400 | `bad_request` |
| 401 | `unauthenticated` |
| 403 | `forbidden` |
| 404 | `not_found` |
| 405 | `method_not_allowed` |
| 409 | `conflict` |
| 413 | `payload_too_large` |
| 415 | `unsupported_media_type` |
| 422 | `validation_failed` |
| 429 | `too_many_requests` (see the `Retry-After` header) |
| 500 | `server_error` |
| 503 | `service_unavailable` |

Any other 4xx returns `request_failed`.

## Rate limits

60 requests per minute per signed-in user, or per IP address for guests.

## Endpoints

### `GET /health`

No authentication. Returns `{"data": {"status": "ok"}}` when the application is running. It does not check the database or queue.

## Conventions for contributors

- Validate input with Form Requests; shape output with API Resources.
- Never log study content, passwords, tokens or provider keys. Database exception messages can include query values, so sensitive values must be hashed or encrypted before they reach a query.
