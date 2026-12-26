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

## Study set generation

Generation runs in the background: create it, then poll until it finishes.

### `POST /generations`

Needs a verified email. Header `Idempotency-Key` (8-100 characters) is required.

| Field | Rules |
|---|---|
| `type` | `pdf`, `note`, `scan` or `pastedText` |
| `file_name` | required, up to 255 characters |
| `text` | up to 150,000 characters |
| `file` | PDF, DOCX, JPEG or PNG, up to 20 MB |

Send **exactly one** of `text` (JSON or form) or `file` (`multipart/form-data`).

The server reads a file during the request, keeps only its text or page images, and never saves the file itself. The kind is detected from the content, not from `type` or `file_name`. Limits:

- PDF: up to 300 pages and 150,000 characters of text. A scanned PDF (pictures of text) is limited to 10 pages.
- DOCX: text only; pictures inside it are ignored.
- JPEG/PNG: up to 50 megapixels. HEIC is not accepted.

A file the server cannot use returns `422` with the reason in `errors.file` and `message`, and does not count against the daily limit.

Returns `202` with `Retry-After` (seconds) and a generation object.

- Send the **same key** to retry a request: you get the same generation and are not billed again. A failed one is run again.
- Send a **new key** to generate afresh (Regenerate).

### `GET /generations/{id}`

Returns `200` with a generation object, only to its owner. Poll every few seconds while `status` is `queued` or `processing`.

```json
{
  "data": {
    "id": "01a2b437-86a4-7b1e-8a70-13382fc4528c",
    "status": "completed",
    "content": {
      "title": "Cells",
      "summaryText": "...",
      "keyConcepts": ["Cell"],
      "takeaways": ["..."],
      "flashcards": [{ "id": "...", "question": "...", "answer": "...", "explanation": null }],
      "questions": [{ "id": "...", "question": "...", "options": ["...", "..."], "correctOptionIndex": 0, "explanation": "" }]
    },
    "error": null
  }
}
```

`title` may be `null`, and any list may be empty. `content` is present only when `status` is `completed`.

| `status` | Meaning |
|---|---|
| `queued`, `processing` | keep polling |
| `completed` | `content` is ready |
| `failed` | `error.code` and `error.message` (safe to show) |
| `expired` | content was purged: 1 hour after first fetch, or 24 hours after creation |

Failure codes: `timeout`, `provider_busy`, `provider_error`, `refused`, `output_too_long`, `invalid_output`, `abandoned`.

### Errors and limits

| Status | `code` | When |
|---|---|---|
| 403 | `email_not_verified` | |
| 409 | `idempotency_conflict` | the key was used for different material |
| 413 | `payload_too_large` | the whole request is over the server's limit |
| 422 | `validation_failed` | bad field or unusable file |
| 429 | `too_many_requests` | more than 10 generation requests in a minute |
| 429 | `quota_exceeded` | 10 generations per user per UTC day; failures do not count |
| 503 | `generation_unavailable` | no provider token, or the daily spend cap is reached |

## Conventions for contributors

- Validate input with Form Requests; shape output with API Resources.
- Never log study content, passwords, tokens or provider keys. Database exception messages can include query values, so sensitive values must be hashed or encrypted before they reach a query.
