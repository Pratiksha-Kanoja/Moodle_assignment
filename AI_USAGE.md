# AI usage

## How I worked

I used Claude Code (an AI coding agent) for most of the implementation. I gave it
the brief and the starter repository, and it proposed the design and wrote the first
drafts of the code, tests and documents. My part was directing the work, running
and testing the result myself, checking it against the brief, and reviewing the
code and decisions so that I can explain and change any of it.

## Where AI tools helped

- **Design.** One `Importer` core shared by the CLI, HTTP API and MCP server, with
  a store interface that has a PostgreSQL and an in-memory implementation (the
  in-memory one keeps unit tests fast).
- **First drafts** of the PHP classes, SQL schema, React UI, Docker setup and tests.
- **Test data.** `bin/generate-csv` produces a messy 200,000-row file, which was
  used to measure memory and time under `memory_limit=128M`.
- **Finding ambiguities** in the brief for DECISIONS.md.

## What I did myself

- **Checked the stack against the brief.** I questioned the choice of PHP and
  confirmed that the brief requires PHP 8.4, PostgreSQL 16 and React + TypeScript.
- **Tested the tool by hand.** I ran the web UI, uploaded the sample file, applied
  it, and edited the CSV to see `update` and the old → new values in the preview.
- **Noticed an unexpected result.** After applying, re-uploading the sample showed
  9 skips instead of the expected 2. Looking into it, 7 were `stale_source`: the
  database still held rows from earlier test runs with newer `source_updated_at`
  values. The tool was right to keep the newer data, but it showed me that a demo
  database must be reset before a clean run. I added the reset command to the
  README.
- **Checked the deliverables against the brief** before submitting: Git repository
  with real history, README, DECISIONS, this file, tests, and `docker compose up`.
- **Reviewed the core code**: `Importer`, `PostgresStore`, `LocalDateTimeParser`
  and the decisions in DECISIONS.md.
  <!-- TODO before submitting: write one or two sentences on what you checked or
  changed while reviewing, in your own words, then delete this comment. -->

## Where AI output was wrong, and how it was caught

**Daylight-saving ambiguity.** The first version of `LocalDateTimeParser` said in
its doc comment that a repeated local time (02:30 on the morning clocks go back in
April) resolves to the *first* occurrence. But the code just called PHP's
`setTime()`, which picks the *second*. The unit test for that case,
`2026-04-05T02:30:00` → `2026-04-04T13:30:00Z`, failed with `14:30Z`. The parser
now checks for an earlier instant with the same wall-clock time and uses that.

**Read-only dry run.** The dry run runs in a `READ ONLY` transaction, and the first
version created an index on a temporary table inside it. PostgreSQL refused this
("cannot execute CREATE INDEX in a read-only transaction"), but only on a database
that already had data. The sample file against an empty database never reached
that code, so it was found only by running the 200,000-row file. The index is now
created with the temp table, before the transaction starts.

**A test that tested nothing.** A generated concurrency test built dates as
`2026-02-0{$i}` starting at `i = 0`, so the first file was all `bad_date` rows. The
test failed for the wrong reason, and checking why showed that the fixture itself
was invalid.

**What I take from this:** each time, the code compiled and looked right. Only
running it on realistic data, and tests that check exact values, exposed the
problems. That is why I tested by hand as well as relying on the test suite.
