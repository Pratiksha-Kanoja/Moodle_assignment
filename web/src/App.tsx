import { useCallback, useEffect, useState } from 'react';
import { ApiError, applyImport, fetchRows, refreshPreview, rejectsUrl, uploadFile } from './api';
import { describeChanges, plural } from './format';
import { ACTIONS, REASONS, type Action, type Reason, type Report, type RowPage, type Stage, type Upload } from './types';

const PAGE_SIZE = 100;

export function App() {
  const [upload, setUpload] = useState<Upload | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [stage, setStage] = useState<Stage>('preview');
  const [actions, setActions] = useState<Action[]>([]);
  const [reasons, setReasons] = useState<Reason[]>([]);
  const [search, setSearch] = useState('');
  const [offset, setOffset] = useState(0);
  const [page, setPage] = useState<RowPage | null>(null);

  const run = useCallback(async (label: string, fn: () => Promise<Upload>) => {
    setBusy(label);
    setError(null);
    try {
      const next = await fn();
      setUpload(next);
      setOffset(0);
      return next;
    } catch (e) {
      setError(e instanceof ApiError ? e.message : String(e));
      return null;
    } finally {
      setBusy(null);
    }
  }, []);

  useEffect(() => {
    if (upload === null || upload[stage] === null) {
      setPage(null);
      return;
    }
    let cancelled = false;
    const timer = setTimeout(() => {
      fetchRows(upload.id, { stage, actions, reasons, q: search, offset, limit: PAGE_SIZE })
        .then((p) => !cancelled && setPage(p))
        .catch((e: unknown) => !cancelled && setError(e instanceof ApiError ? e.message : String(e)));
    }, 200);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [upload, stage, actions, reasons, search, offset]);

  const onFile = async (file: File | undefined) => {
    if (!file) return;
    setStage('preview');
    setActions([]);
    setReasons([]);
    setSearch('');
    setUpload(null);
    await run(`Uploading and previewing ${file.name}…`, () => uploadFile(file));
  };

  const onApply = async () => {
    if (upload?.preview == null) return;
    const p = upload.preview;
    const lines = [
      `Apply ${p.file}?`,
      `${plural(p.actions.create, 'create')}, ${plural(p.actions.update, 'update')}.`,
      `${plural(p.removals.count, 'stored enrolment')} not in the file will be REMOVED.`,
      `${plural(p.actions.skip + p.actions.conflict, 'row')} will be skipped.`,
    ];
    if (!window.confirm(lines.join('\n'))) return;
    const next = await run('Applying…', () => applyImport(upload.id));
    if (next) setStage('result');
  };

  const toggle = <T,>(list: T[], value: T): T[] => (list.includes(value) ? list.filter((v) => v !== value) : [...list, value]);
  const report = upload?.[stage] ?? null;

  return (
    <main>
      <header>
        <h1>Enrolment Sync</h1>
        <p className="muted">Upload an SIS export, check what will change, then apply it.</p>
      </header>

      <section className="card">
        <label className="upload">
          <span>CSV file</span>
          <input type="file" accept=".csv,text/csv" disabled={busy !== null} onChange={(e) => void onFile(e.target.files?.[0])} />
        </label>
        {busy && <p className="busy">{busy}</p>}
        {error && <p className="error" role="alert">{error}</p>}
        {upload?.error && <p className="error">{upload.error}</p>}
      </section>

      {upload?.preview && (
        <>
          <section className="card">
            <div className="toolbar">
              <div className="tabs" role="tablist">
                <button role="tab" aria-selected={stage === 'preview'} onClick={() => { setStage('preview'); setOffset(0); }}>
                  Preview
                </button>
                <button role="tab" aria-selected={stage === 'result'} disabled={upload.result === null} onClick={() => { setStage('result'); setOffset(0); }}>
                  Result
                </button>
              </div>
              <div className="buttons">
                <button disabled={busy !== null} onClick={() => void run('Re-checking against the database…', () => refreshPreview(upload.id))}>
                  Refresh preview
                </button>
                <a className="button" href={rejectsUrl(upload.id, stage)} download>
                  Download rejects.csv
                </a>
                <button className="primary" disabled={busy !== null || upload.result !== null} onClick={() => void onApply()}>
                  {upload.result ? 'Applied' : 'Apply import'}
                </button>
              </div>
            </div>
            {report && <Summary report={report} stage={stage} active={actions} onPick={(a) => { setActions(toggle(actions, a)); setOffset(0); }} />}
          </section>

          <section className="card">
            <div className="filters">
              <fieldset>
                <legend>Action</legend>
                {ACTIONS.map((a) => (
                  <label key={a} className={`chip ${a}`}>
                    <input type="checkbox" checked={actions.includes(a)} onChange={() => { setActions(toggle(actions, a)); setOffset(0); }} />
                    {a}
                  </label>
                ))}
              </fieldset>
              <fieldset>
                <legend>Reason</legend>
                <select
                  multiple
                  value={reasons}
                  onChange={(e) => { setReasons(Array.from(e.target.selectedOptions, (o) => o.value as Reason)); setOffset(0); }}
                >
                  {REASONS.map((r) => (
                    <option key={r} value={r}>
                      {r} ({report?.reasons[r] ?? 0})
                    </option>
                  ))}
                </select>
              </fieldset>
              <label className="search">
                Search
                <input type="search" placeholder="email, course, message…" value={search} onChange={(e) => { setSearch(e.target.value); setOffset(0); }} />
              </label>
            </div>
            {page && <RowsTable page={page} onPage={setOffset} />}
          </section>
        </>
      )}
    </main>
  );
}

function Summary(props: { report: Report; stage: Stage; active: Action[]; onPick: (a: Action) => void }) {
  const { report, stage } = props;
  return (
    <div>
      <p>
        <strong>{report.file}</strong> — {plural(report.rows, 'row')}
        {stage === 'preview' ? ' (nothing has been written yet)' : ` applied in ${report.seconds}s`}
      </p>
      <div className="counts">
        {ACTIONS.map((a) => (
          <button key={a} className={`count ${a} ${props.active.includes(a) ? 'active' : ''}`} onClick={() => props.onPick(a)}>
            <span className="n">{report.actions[a].toLocaleString()}</span>
            <span>{a}</span>
          </button>
        ))}
      </div>
      {(stage === 'preview' ? report.removals.count : report.removed) > 0 && (
        <div className="removals">
          <strong>
            {stage === 'preview'
              ? `${plural(report.removals.count, 'stored enrolment')} not in this file will be removed on apply.`
              : `${plural(report.removed, 'enrolment')} not in the file were removed.`}
          </strong>
          {stage === 'preview' && (
            <ul>
              {report.removals.sample.slice(0, 10).map((r) => (
                <li key={`${r.email}|${r.course_code}`}>
                  {r.email} — {r.course_code} ({r.role})
                </li>
              ))}
              {report.removals.count > 10 && <li>…</li>}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}

function RowsTable({ page, onPage }: { page: RowPage; onPage: (offset: number) => void }) {
  const last = Math.min(page.offset + page.rows.length, page.total);
  return (
    <div>
      <div className="pager">
        <span>
          {page.total === 0 ? 'No matching rows' : `Rows ${(page.offset + 1).toLocaleString()}–${last.toLocaleString()} of ${page.total.toLocaleString()}`}
        </span>
        <button disabled={page.offset === 0} onClick={() => onPage(Math.max(0, page.offset - page.limit))}>
          ← Previous
        </button>
        <button disabled={last >= page.total} onClick={() => onPage(page.offset + page.limit)}>
          Next →
        </button>
      </div>
      <table>
        <thead>
          <tr>
            <th>Row</th>
            <th>Action</th>
            <th>Reason</th>
            <th>Email</th>
            <th>Course</th>
            <th>Role</th>
            <th>What and why</th>
          </tr>
        </thead>
        <tbody>
          {page.rows.map((row) => (
            <tr key={row.line}>
              <td className="num">{row.line}</td>
              <td><span className={`badge ${row.action}`}>{row.action}</span></td>
              <td><code>{row.reason}</code></td>
              <td>{row.raw.email}</td>
              <td>{row.raw.course_code}</td>
              <td>{row.raw.role}</td>
              <td>
                {row.message}
                {describeChanges(row.changes) && <div className="changes">{describeChanges(row.changes)}</div>}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
