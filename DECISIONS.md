# Decisions

Each section names an ambiguity or gap in the brief, what I chose, and why.

## Data model

**What identifies an enrolment?** The brief says email identifies a person, and
`role_conflict_in_file` treats two rows for the same email and course with
different roles as a conflict. So an enrolment is *(person, course)* and role is
one of its attributes. A role change between imports is an `update`, not a new
enrolment. Schema: `users` (unique normalised email, names) and `enrolments`
(unique `(user_id, course_code)`), plus `import_runs` as an audit log of applies.

**Names belong to the person, but arrive per row.** One person can appear in
several rows with different names (the sample has `user15@example.com` as
"John Doe" and "Wiremu Garcia"). If each row wrote its own names, the last row
would win, and a re-import could flip names back and forth. Instead, among the
rows that survive the in-file rules, the row with the newest `source_updated_at`
supplies the person's names (ties: the earliest row). Other rows only create the
person if missing. A row that changes a stored name is shown as an `update` with
the name change listed.

## "The file is the source of truth"

**Does that mean deleting enrolments that are not in the file?** I read it as
yes: after an import, the database must match the file, so stored enrolments
the file no longer mentions are removed. Because this is destructive:

- the preview shows the number of removals and a sample of them in every
  interface (text CLI summary, UI warning, API and MCP reports) before anything
  is written, and the UI's apply confirmation repeats the count;
- an invalid row still protects its stored enrolment if its email and course are
  usable. A typo in a date must not delete someone's enrolment;
- a file with a header and no data rows is refused rather than treated as
  "remove everything", since that is far more likely a truncated export;
- people (users) are never deleted, only enrolments.

The required JSON shape (`{"rows":[...]}`, "exactly this shape") has no place for
removals, so the JSON output does not include them; the summary on stderr does.
**If the file is meant to be partial (a delta), this rule is wrong** and removal
should be switched off; it is one call in `Importer::run()`.

**Rows that are rejected** (skip/conflict) leave the stored data as it was. So
after an import, the database matches the file's *valid* rows.

## Classification rules

**Fixed reason codes.** The JSON contract allows only eight reasons, so some
problems map onto the closest one, with the exact problem in the message:

- unknown role (`lecturer`) or status (`deleted`) → `missing_field` (the row has
  no usable value for that field);
- more fields than the header, with non-empty extras (usually an unquoted comma
  in a name, which shifts every column) → `missing_field`;
- a row older than the *stored* enrolment → `skip` / `stale_source` (the brief
  defines `stale_source` for in-file rows; the meaning is the same).

**Several problems in one row.** Every problem is listed in the message, but the
row gets one reason: the first of `missing_field`, `invalid_email`, `bad_date`,
`ends_before_start` (the order the brief lists them).

**Duplicate vs stale in the file.** The brief says the first occurrence wins.
I applied that literally: a later row with the same email, course and role is
`duplicate_in_file` if its `source_updated_at` is the same or *newer*, and
`stale_source` if older. There is a tension here: a later, newer row is dropped
in favour of an older first row, which goes against "never overwrite with older
data". I followed the explicit rule; it's a question to raise with the SIS owners.

**Role conflicts** cover every valid row sharing the email and course, including
rows that would otherwise be duplicates. None of them is applied, since we can't
tell which role is right.

**Invalid rows take no part** in the in-file checks: if row 3 is invalid and
row 4 is the first valid row for that enrolment, row 4 is the first occurrence.

**Comparison with the database** (for rows that survive the in-file rules):
- no stored enrolment → `create`;
- stored `source_updated_at` newer than the row → `skip` / `stale_source`;
- any difference, including a newer `source_updated_at` with otherwise equal
  data → `update`, listing each changed field (old → new);
- otherwise → `unchanged`.

An equal timestamp with different data is treated as an update (it is not
older, so the rule allows it).

## Line numbers and CSV parsing

- `line` is the 1-based data record, header excluded. A quoted value that spans
  several physical lines is one record. **Blank lines are ignored and not
  counted**, so a trailing newline or blank separator lines do not produce
  phantom rows. If reviewers count blank lines as rows, this is the place to change.
- Several exporting systems: accepted variations are a UTF-8 BOM, CRLF, comma /
  semicolon / tab / pipe delimiters (detected from the header), header names in
  any case with spaces or hyphens (`First Name` → `first_name`), columns in any
  order, and extra columns (such as `notes`), which are ignored.
- Invalid UTF-8 values are converted from Windows-1252 (the usual culprit).
  UTF-16 files are refused with a clear message instead of being misread.
- A missing required column, an empty file or a duplicated header name fails
  the whole file. These problems aren't per-row.

## Validation and normalisation

- **Required fields:** all nine columns. `ends_at` is required (there are no
  open-ended enrolments in the brief). `ends_at` equal to `starts_at` is allowed;
  only strictly earlier is `ends_before_start`.
- **Email:** trimmed (including non-breaking and zero-width spaces), a
  `mailto:` prefix or `<...>` brackets removed, lower-cased. Lower-casing the
  local part is technically lossy, but SIS systems treat case as noise, and
  `user15@` vs `USER15@` must be the same person. Valid means exactly one `@`,
  PHP's RFC validation (Unicode allowed), and a dot in the domain.
- **Display names:** whitespace trimmed and collapsed, control characters
  removed, Unicode NFC. Names that are *entirely* upper or lower case are
  title-cased (`JANE O'BRIEN` → `Jane O'Brien`). Mixed-case names are kept as
  given, because no rule can restore `McDonald` or `van der Berg`.
- **Course code:** trimmed and upper-cased. **Role, status:** trimmed, lower-cased.

## Time

- Timestamps without an offset are Pacific/Auckland local time (configurable)
  and stored as UTC `timestamptz`. The DB session runs in UTC.
- Accepted: `YYYY-MM-DDTHH:MM[:SS[.fff]]`, a space instead of `T`, and a bare
  date (local midnight). A value that does carry `Z` or `±HH:MM` keeps that
  offset rather than having it silently ignored. Formats like `03/11/2026` are
  rejected as `bad_date` because day/month order can't be known.
- **Daylight saving:** a local time that does not exist (02:00–02:59 on the
  last Sunday of September) is `bad_date`. A local time that happens twice
  (02:00–02:59 on the first Sunday of April) resolves to the first occurrence
  (daylight time). PHP picks the second one by default, so this is handled
  explicitly and tested.
- In-file stale/duplicate comparison uses whole seconds.

## Import mechanics

- **Memory:** a 200,000-row file in 128 MB. The file is streamed three times
  (index, choose name rows, classify) instead of loaded. Memory is roughly one
  small integer array entry per distinct enrolment and person. Database lookups
  and writes are done in chunks of 1,000 rows. Measured on the generated
  200,000-row file: about 55 MB peak, 16 s dry run, 22 s apply, on a laptop.
  This trades CPU (validating each row three times) for memory.
- **Dry run** runs in a `READ ONLY` transaction, so the database refuses
  any write. It works against a database without tables (everything is
  `create`), because reviewers run it against an empty database. Applying
  without tables is an error that says to run `create-schema`.
- **Apply** is one transaction: all or nothing. It re-classifies inside the
  transaction, so it never acts on a stale preview.
- **Idempotency:** writes use `ON CONFLICT ... DO UPDATE ... WHERE` with
  `IS DISTINCT FROM`, so unchanged rows are not rewritten at all. A test checks
  that no row's `xmin` changes on a second import.
- **Never overwrite with older data** is enforced in SQL too
  (`WHERE stored.source_updated_at <= incoming.source_updated_at`), so it holds
  even against a writer that classified before newer data landed.

## Concurrency

Two applies at the same time: the second fails fast with a clear message (CLI
exit code 3, HTTP 409, MCP tool error) and changes nothing. A transaction-scoped
advisory lock (`pg_try_advisory_xact_lock`) serialises applies and is released
automatically even if the process dies. I chose fail-fast over waiting so a
stuck import is visible instead of piling up waiting requests. Previews don't
take the lock; they read a consistent snapshot. The SQL guards above protect
data even from writers that bypass the lock.

## Interfaces

- **CLI JSON:** stdout contains only the JSON document. It is held in a temp
  stream (spills to disk) and printed only after the import succeeded, so a failure
  never leaves half a JSON document. Errors and the summary go to stderr.
- **Invalid arguments** (unknown option, missing value, bad `--format`, extra
  positional arguments) exit with code 2 and the usage text, without touching
  the database or needing configuration.
- **API:** uploads are kept on disk under `SYNC_STORAGE_DIR` with the preview
  rows as JSON lines, so the UI can page and filter 200,000 rows without
  re-running the import. Apply is refused (409) until the upload has been
  previewed, or if the stored file changed.
- **rejects.csv** has `line, action, reason, problem` and then the original
  columns. Values starting with `= + - @` get a leading `'` so spreadsheet apps
  don't execute them as formulas.
- **MCP:** the token is an HMAC over (real path, sha256 of the content, expiry
  1 hour). Editing the file after the preview invalidates it. The secret is
  random per server process unless `SYNC_TOKEN_SECRET` is set.

## Configuration

No connection settings in code. `DB_NAME`, `DB_USER` and `DB_PASSWORD` are
required (clear error if missing); `DB_HOST`/`DB_PORT` default to
`localhost:5432`. The `sync/sync` defaults in `docker-compose.yml` come from
the starter and are for local development only.

## Not done / would do next

- Removal is all-or-nothing. A real deployment would want a safety threshold
  (e.g. refuse to remove more than N% of enrolments without `--allow-mass-removal`).
- The PHP built-in web server is single-threaded; fine for this tool, not for
  production. The API is unauthenticated.
- Uploaded files in `storage/` are never cleaned up.
- Course codes are not checked against a course catalogue (there isn't one in the brief).
