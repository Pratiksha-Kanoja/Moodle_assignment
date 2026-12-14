# Enrolment Sync

Loads student information system (SIS) enrolment exports (CSV) into PostgreSQL.
One import core is shared by a CLI, a small HTTP API with a React web UI, and an
MCP server.

```
Upload -> Parse -> Validate -> Diff preview -> Apply
```

Every data row is classified as `create`, `update`, `unchanged`, `skip` or
`conflict`, with a reason code (`ok`, `invalid_email`, `missing_field`,
`bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`,
`duplicate_in_file`) and a human-readable explanation. Nothing is written until
you apply, and applying makes the database match the file.

Design choices and every ambiguity in the brief are in [DECISIONS.md](DECISIONS.md).

## Quick start (Docker)

```bash
docker compose up
```

This starts:

| Service | URL | What |
|---|---|---|
| `db` | `localhost:5432` | PostgreSQL 16 (also creates a `sync_test` database for the tests) |
| `api` | http://localhost:8080 | PHP 8.4 API; installs Composer packages and runs `create-schema` on start |
| `web` | http://localhost:5173 | React + TypeScript (Vite) UI, proxies `/api` to the API |

Open http://localhost:5173, choose a CSV, review the preview, then press **Apply import**.

Run the CLI inside the API container:

```bash
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

To start again from an empty database (for example before showing the sample
file, whose expected result assumes no stored data):

```bash
docker compose exec db psql -U sync -d sync -c "TRUNCATE enrolments, users, import_runs RESTART IDENTITY CASCADE"
```

## Running without Docker

Requirements: PHP 8.4 with `pdo_pgsql`, `mbstring` (and ideally `intl`), Composer,
Node 22+, PostgreSQL 16.

```bash
cp .env.example .env          # then edit the DB_* values
composer install
php bin/sync create-schema
php -d upload_max_filesize=256M -d post_max_size=256M -S localhost:8080 public/index.php
```

In another terminal:

```bash
cd web && npm install && npm run dev
```

## CLI

```
php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects=<csv>]
php bin/sync create-schema
php bin/sync help
```

- `--dry-run` classifies every row inside a read-only transaction; the database
  is never modified. It works against an empty database, even one without tables.
- `--format=json` prints exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}`
  on stdout. `line` is the 1-based data row (header excluded). The human summary goes
  to stderr so stdout stays machine-readable.
- `--format=text` (default) prints one line per row with the explanation, then a summary,
  including how many stored enrolments are not in the file and will be (or were) removed.
- `--rejects=<csv>` writes the rows that need fixing (skip/conflict) with the original
  values, the reason and the problem.

Exit codes: `0` success, `1` error (unreadable file, bad header, database problem,
missing schema), `2` invalid arguments, `3` another import is being applied.

Generate a large messy file for load testing:

```bash
php bin/generate-csv 200000 /tmp/big.csv
php -d memory_limit=128M bin/sync import --file /tmp/big.csv --dry-run --format=json > /dev/null
```

## Web UI

Upload a file and the preview appears: counts per action (click one to filter),
a warning listing stored enrolments that the file no longer contains, filters by
action and reason, free-text search, and a paged table that shows for each row
what will change (`status: active → suspended`) and why. **Download rejects.csv**
gives the rows that need fixing. **Apply import** asks for confirmation, then the
**Result** tab shows what was actually done. **Refresh preview** re-checks the same
file against the current database.

## HTTP API

| Method & path | Purpose |
|---|---|
| `GET /api/health` | liveness |
| `POST /api/imports` | multipart field `file`; stores the upload and returns its preview |
| `GET /api/imports/{id}` | upload metadata, preview report and apply result |
| `GET /api/imports/{id}/rows` | `stage=preview\|result`, `action=a,b`, `reason=a,b`, `q=`, `offset=`, `limit=` (max 500) |
| `POST /api/imports/{id}/preview` | re-run the preview against the current database |
| `POST /api/imports/{id}/apply` | apply; `409` if not previewed or another import is running |
| `GET /api/imports/{id}/rejects.csv` | rows that need fixing, `stage=preview\|result` |

Errors are JSON: `{"error":{"message":"...","code":"..."}}`.

## MCP server (optional extra)

`php bin/mcp` speaks MCP over stdio with two tools:

- `preview_import { path }` returns counts, removals, sample rows and a **token**.
- `apply_import { path, token }` refuses to run unless the token was issued by
  `preview_import` for the same path and the same file content (sha256), within an hour.

Example client configuration:

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "php",
      "args": ["/path/to/repo/bin/mcp"],
      "env": { "DB_HOST": "localhost", "DB_NAME": "sync", "DB_USER": "sync", "DB_PASSWORD": "sync" }
    }
  }
}
```

## Tests

```bash
composer test                                     # unit tests; database tests are skipped
TEST_DB_NAME=sync_test TEST_DB_HOST=localhost \
  TEST_DB_USER=sync TEST_DB_PASSWORD=sync composer test   # everything
vendor/bin/phpunit --exclude-group slow           # skip the 200,000-row test (~30 s)
docker compose run --rm test                      # everything, inside Docker
cd web && npm test                                # UI helpers (Vitest)
```

The integration tests **drop and recreate the tables** in the `TEST_DB_NAME`
database, so point them at a database used only for tests.

What the tests prove (most important first):

- the sample file gives exactly the expected `{"rows":[...]}` against an empty
  database, through the real CLI, and the dry run creates nothing;
- importing the same file twice rewrites no row (checked with PostgreSQL `xmin`);
- older data never overwrites newer data, also at the SQL level;
- a 200,000-row file imports under `memory_limit=128M`;
- concurrent applies are refused cleanly, and parallel CLI runs leave consistent data;
- in-file rules (duplicate, stale, role conflict, invalid rows taking no part);
- removals, and that an invalid row still protects its stored enrolment;
- normalisation, Pacific/Auckland → UTC conversion including both daylight-saving edges,
  messy CSV (BOM, delimiters, encodings, multi-line fields), argument errors,
  and the MCP token rules.

## Configuration

Environment variables (a `.env` file in the project root is read too; real
environment variables win). See [.env.example](.env.example).

| Variable | Default | Meaning |
|---|---|---|
| `DB_HOST` | `localhost` | PostgreSQL host |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | required | database name |
| `DB_USER` | required | database user |
| `DB_PASSWORD` | required | database password |
| `SYNC_TIMEZONE` | `Pacific/Auckland` | time zone the CSV timestamps are written in |
| `SYNC_STORAGE_DIR` | `./storage` | where the API keeps uploads and previews |
| `SYNC_TOKEN_SECRET` | random per process | HMAC secret for MCP preview tokens |
| `CORS_ORIGINS` | `http://localhost:5173` | origins allowed to call the API directly |
| `API_URL` | `http://localhost:8080` | where the Vite dev server proxies `/api` |

## Layout

```
bin/sync, bin/mcp, bin/generate-csv   entry points
public/index.php                      HTTP front controller
src/Csv/                              streaming CSV reader
src/Import/                           validation, normalisation, Importer (the shared core)
src/Store/                            persistence boundary: PostgresStore, InMemoryStore
src/Db/                               connection and schema
src/Cli/, src/Http/, src/Mcp/         thin adapters over the Importer
web/                                  React + TypeScript UI
tests/Unit, tests/Integration         PHPUnit
```
