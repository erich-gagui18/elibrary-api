# E-Library API — Backend Overlay (Laravel 11/12)

This folder is NOT a full Laravel app. It contains only the E-Library files.
Drop it onto a fresh Laravel project (steps below).

## 1. Create the Laravel project (needs PHP 8.2+ and Composer)

```bash
composer create-project laravel/laravel elibrary-api
cd elibrary-api
php artisan install:api        # installs Sanctum, adds routes/api.php, adds HasApiTokens to User
```

## 2. Copy this overlay into the project

Copy everything from this folder into `elibrary-api/`, **overwriting** when asked
(`routes/api.php` will be replaced). Folders merge; nothing else is touched.

Then append the lines in `.env.elibrary.example` to your `.env`.

## 3. Configure the database (.env)

```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=elibrary
DB_USERNAME=root
DB_PASSWORD=
```
Create an empty `elibrary` database in phpMyAdmin/XAMPP first.

## 4. Migrate, import 200+ books, run

```bash
php artisan migrate
php artisan books:import --count=220     # needs internet; pulls from Project Gutenberg
php artisan serve                        # http://127.0.0.1:8000/api/health
php artisan test                         # runs the feature tests
```

## API reference (Phase 1)

| Method | Endpoint | Auth | Purpose |
|---|---|---|---|
| GET | /api/health | none | Connectivity check |
| POST | /api/register | none | name, email, password, password_confirmation -> token |
| POST | /api/login | none | email, password -> token |
| POST | /api/logout | Bearer | Revoke current token |
| GET | /api/me | Bearer | Current user |
| POST | /api/guest/start | none | Start guest session -> token (send as `X-Guest-Token`) |
| GET | /api/books | none | `?q=&category=&author=&per_page=` |
| GET | /api/books/{id} | none | Book details |
| GET | /api/categories | none | Categories + counts |
| GET | /api/books/{id}/download | Bearer **or** X-Guest-Token | Logs download, returns file URL. 429 when over limit |
| GET | /api/downloads/status | Bearer **or** X-Guest-Token | limit / used / remaining |
| GET/POST | /api/library | Bearer | My Library list / add `{book_id}` |
| PATCH | /api/library/{id}/favorite | Bearer | Toggle favorite |
| DELETE | /api/library/{id} | Bearer | Remove from library |

Limits (guest 5, member 10) live in `config/elibrary.php` and are enforced in
`DownloadController`, never on the client.

## Deploying

- **Docker (local):** `docker compose up --build`
- **Wasmer Edge:** `wasmer.toml` is included. Run `wasmer login`, then `wasmer deploy`.
  Set secrets with `wasmer app secrets create APP_KEY <value>` (and DB credentials).
  Do not store book files on the server disk; only metadata is stored, files link to Gutenberg.
- **CI:** `.github/workflows/ci.yml` runs the tests and builds the Docker image on every push.

## Notes
- Requires Laravel 11+ (the User model's `password` => `hashed` cast hashes passwords on create).
- Gutendex metadata varies by book; the importer skips entries lacking an EPUB link or cover.

## AI assistant (agent)

`POST /api/agent/chat` (members with a Bearer token or guests with `X-Guest-Token`, 20 requests per minute).

Body: `{ "messages": [{ "role": "user", "content": "Recommend a short adventure book" }] }`
Response: `{ "reply": "...", "actions": [{ "type": "save_to_library", "book_id": 1, "title": "..." }], "tools": [{ "name": "search_books", "args": {} }], "out_of_scope": false, "usage": { "limit": 5, "used": 1, "remaining": 4 } }`

The model is Gemini (free tier) with function calling. Tools run real queries on the books and library tables:
`search_books`, `get_book_details`, `compare_books`, `list_categories`, `my_library`, `save_to_library`.
`save_to_library` never writes. It returns a proposed action, and the app's Confirm button calls `POST /api/library`.

Setup: create a key at https://aistudio.google.com/apikey, then in `.env` set `GEMINI_API_KEY=...` (optional `GEMINI_MODEL`, default `gemini-3.8-flash,gemini-3.6-flash`) and run `php artisan config:clear`. Never commit the key.

### Scope: the catalog only

The assistant answers only about books in this catalog (their authors, categories, and the user's own library). Everything else (general knowledge, news, maths, coding, homework, opinions, role-play, questions about its own instructions) gets one fixed refusal and `out_of_scope: true` in the response. Three layers enforce this on the server (`app/Services/AgentScope.php`):
1. a pre-filter that refuses obvious "ignore your rules" attempts before any AI call,
2. strict scope rules in the system prompt (both Groq and Gemini): facts only from tool results, otherwise the model replies with the marker `OUT_OF_SCOPE`,
3. a post-check that swaps any reply containing that marker for the fixed refusal and drops any proposed action.
A question longer than `AI_MAX_QUESTION_CHARS` (500) is rejected with 422.

### Daily question limits

Enforced by the backend (`app/Services/AgentUsage.php`), counted from the `agent_logs` table:

| Who | Questions per day | Setting |
|---|---|---|
| Guest (per guest session) | 5 | `AI_GUEST_DAILY_LIMIT` |
| Member | 30 | `AI_MEMBER_DAILY_LIMIT` |
| Admin | 100 | `AI_ADMIN_DAILY_LIMIT` |

- `0` means unlimited. The day runs from midnight to midnight in `AI_LIMIT_TIMEZONE` (default `Asia/Manila`).
- An answer and an out-of-scope refusal both count. A question that fails because the AI service is down does not.
- Over the limit: **HTTP 429** with `message`, `code: "daily_limit"`, `tier`, `limit`, `used`, `remaining: 0`, `resets_at`, and a `Retry-After` header. The AI is not called.
- Every successful chat response also carries `usage: { tier, limit, used, remaining, resets_at }`. `GET /api/agent/usage` (Bearer or `X-Guest-Token`) returns the same object, so the apps can show "X questions left today".
- Optional `AI_GUEST_IP_DAILY_LIMIT` (default `0` = off) also caps guests per network address so a new guest session cannot reset the count. Turn it on only after confirming `$request->ip()` shows the real visitor address behind Wasmer's proxy.
- Run `php artisan migrate` (adds `guest_session_id`, `ip`, `out_of_scope` to `agent_logs`), including on TiDB.

## Reading in the app

`GET /api/books/{id}/read?page=1&chars=3000` returns `{ title, author, page, total_pages, text }`.
The API downloads the book's plain text from Project Gutenberg once, removes the license header and footer, joins hard-wrapped lines, caches it in `storage/app/private/gutenberg/` (or `storage/app/gutenberg/`), and serves it page by page.
Reading is not a download, so it does not use the guest (5) or member (10) download limit. If Gutenberg is down and the book is not cached yet, the API returns 503 with a friendly message.

## Admin dashboard (analytics)

`GET /api/admin/stats` (Bearer token of an account whose `role` is `admin`; 401 without a token, 403 for members).
Returns `totals`, `downloads_per_day` (14 days), `top_books`, `by_category`, `assistant` (requests, chained tool calls, failures, tools used), `recent_downloads` and `recent_members`.
The website shows it at `/#/admin`.

- Make an admin: register normally, then run `php artisan admin:make you@example.com` (`--revoke` undoes it).
- Assistant usage is recorded in the `agent_logs` table (migration `2026_12_01_000001`). Run `php artisan migrate` on every database that is used, including TiDB.

## PDF downloads and the full text endpoint

- `GET /api/books/{id}/download` now authorizes a **PDF** download: it checks the limit, makes sure the book's text can be loaded (the same text the reader uses), counts the download and returns `{ format: "pdf", title, author, limit, used, remaining }`. If the text is unavailable it returns 503 and does not count.
- `GET /api/books/{id}/text` returns `{ title, author, text }`: the whole cleaned book. The website and the Android app build the PDF from it. Chapter-style headings start with `# ` (also in `/read` pages), so the reader and the PDF look the same.
- The EPUB mirror fallback (`DownloadSource`) was removed, because downloads are PDFs now.

## Bookmarks and the Account summary

Members only (Bearer token). Run `php artisan migrate` on every database that is used, including TiDB, for the `bookmarks` table.

| Method | Path | What it does |
|---|---|---|
| GET | `/api/bookmarks` | All of the member's bookmarks with the book title (Account page) |
| GET | `/api/books/{id}/bookmarks` | The member's bookmarks in one book, by page |
| POST | `/api/books/{id}/bookmarks` | `{ page, label? }` adds a bookmark; the same page again updates it (max 100 per book) |
| DELETE | `/api/bookmarks/{id}` | Removes one (404 if it is not yours) |
| GET | `/api/account/summary` | Profile, email confirmed, download allowance, saved/favorites/bookmarks/downloads counts and the 8 latest downloads |

A bookmark is a page number, and both apps read pages of 3000 characters, so a bookmark opens the same page on the website and in the Android app.
