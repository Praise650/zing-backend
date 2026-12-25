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

`email_not_verified` (403) is returned by routes that need a verified email. Any other 4xx returns `request_failed`.

## Rate limits

60 requests per minute per signed-in user, or per IP address for guests. Stricter limits:

- `register`, `login`, `forgot-password` (shared): 5 per minute per email and IP, 20 per minute per IP.
- `email/resend`, `PATCH me`, `DELETE me` (shared): 5 per minute per user.

## Endpoints

### `GET /health`

No authentication. Returns `{"data": {"status": "ok"}}` when the application is running. It does not check the database or queue.

## Authentication

Send `Authorization: Bearer <token>`. A token lasts 90 days and belongs to one device. There is no refresh; on `401`, sign in again. Emails are lower-cased.

A user object:

```json
{ "id": "1", "name": "Alex Morgan", "email": "alex@uni.edu", "email_verified": false }
```

| Endpoint | Auth | Body | Success |
|---|---|---|---|
| `POST /auth/register` | no | `name` (2-100), `email`, `password` (8-72), `device_name`? | 201 `data.user`, `data.token`, `data.expires_at` |
| `POST /auth/login` | no | `email`, `password`, `device_name`? | 200, same as register |
| `POST /auth/logout` | yes | | 204, revokes this token only |
| `POST /auth/forgot-password` | no | `email` | 200 `data.message`, whether or not the account exists |
| `POST /auth/email/resend` | yes | | 200 `data.message` |
| `GET /me` | yes | | 200 `data` (user) |
| `PATCH /me` | yes | `name`?, `email`?, `current_password` (required if `email` changes) | 200 `data` (user) |
| `DELETE /me` | yes | `password` | 204, account and tokens removed |

- A wrong email or password at login is a `422` on `email`.
- Registering, or changing the email, sends a verification link. The token works before verification; generation will require it.
- Verification and reset links open web pages served by this application (valid for 60 minutes). They are built from `APP_URL`, so it must be the address users can reach.
- A password reset signs out every device.

## Conventions for contributors

- Validate input with Form Requests; shape output with API Resources.
- Never log study content, passwords, tokens or provider keys. Database exception messages can include query values, so sensitive values must be hashed or encrypted before they reach a query.
