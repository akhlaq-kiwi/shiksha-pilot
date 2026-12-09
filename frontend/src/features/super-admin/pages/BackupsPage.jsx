import React, { useState, useEffect, useRef, useCallback } from 'react';
import { DatabaseBackup, Database, FileCode2, Trash2, RefreshCw, CheckCircle2, XCircle, Loader2, ShieldCheck, Cloud, HardDrive } from 'lucide-react';
import { Card, CardContent } from '../../../common/ui/card';
import { Table, TableHeader, TableRow, TableHead, TableBody, TableCell } from '../../../common/ui/table';
import { Button } from '../../../common/ui/button';
import { platformService } from '../../../common/services/platformService';
import { useToast } from '../../../common/components/Toast';
import { useConfirm } from '../../../common/components/ConfirmDialog';
import { formatDateTime, formatNumber } from '../../../common/utils/format';

const POLL_MS = 5000;

function formatBytes(bytes) {
  const n = Number(bytes);
  if (!n) return '—';
  const units = ['B', 'KB', 'MB', 'GB'];
  const i = Math.min(Math.floor(Math.log(n) / Math.log(1024)), units.length - 1);
  return `${(n / 1024 ** i).toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

function formatDuration(start, end) {
  if (!start || !end) return '—';
  const secs = Math.max(0, Math.round((new Date(end) - new Date(start)) / 1000));
  if (Number.isNaN(secs)) return '—';
  return secs < 60 ? `${secs}s` : `${Math.floor(secs / 60)}m ${secs % 60}s`;
}

function StatusBadge({ status }) {
  if (status === 'COMPLETED') {
    return (
      <span className="inline-flex items-center gap-1 rounded-full bg-emerald-500/10 px-2.5 py-1 text-[11px] font-bold text-emerald-700 dark:text-emerald-400">
        <CheckCircle2 className="h-3 w-3" /> Completed
      </span>
    );
  }
  if (status === 'FAILED') {
    return (
      <span className="inline-flex items-center gap-1 rounded-full bg-red-500/10 px-2.5 py-1 text-[11px] font-bold text-red-700 dark:text-red-400">
        <XCircle className="h-3 w-3" /> Failed
      </span>
    );
  }
  return (
    <span className="inline-flex items-center gap-1 rounded-full bg-amber-500/10 px-2.5 py-1 text-[11px] font-bold text-amber-700 dark:text-amber-400">
      <Loader2 className="h-3 w-3 animate-spin" /> Running
    </span>
  );
}

export default function BackupsPage() {
  const toast = useToast();
  const confirm = useConfirm();
  const [backups, setBackups] = useState([]);
  const [loading, setLoading] = useState(true);
  const [creating, setCreating] = useState(false);
  // `${id}:${part}` of the download in flight, and id of a delete in flight
  const [downloading, setDownloading] = useState(null);
  const [deletingId, setDeletingId] = useState(null);
  const pollRef = useRef(null);

  const loadBackups = useCallback(async ({ silent = false } = {}) => {
    if (!silent) setLoading(true);
    try {
      const data = await platformService.getBackups();
      setBackups(Array.isArray(data) ? data : []);
    } catch (err) {
      if (!silent) toast.error(err.message || 'Failed to load backups.');
    }
    if (!silent) setLoading(false);
  }, [toast]);

  useEffect(() => {
    loadBackups();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // While any backup is running (here or from another admin), refresh the list.
  const anyRunning = creating || backups.some((b) => b.status === 'RUNNING');
  useEffect(() => {
    if (!anyRunning) return undefined;
    pollRef.current = setInterval(() => loadBackups({ silent: true }), POLL_MS);
    return () => clearInterval(pollRef.current);
  }, [anyRunning, loadBackups]);

  const handleCreate = async () => {
    const ok = await confirm({
      title: 'Take a full backup?',
      message:
        'This creates one backup folder on secure S3 storage with two parts: the entire database (all schools) ' +
        'and the deployed code including the server .env file. It can take a few minutes. The app stays usable while it runs.',
      confirmLabel: 'Start backup',
    });
    if (!ok) return;

    setCreating(true);
    // Show the RUNNING row straight away.
    setTimeout(() => loadBackups({ silent: true }), 800);
    try {
      const backup = await platformService.createBackup();
      toast.success(
        `Database ${formatBytes(backup?.size_bytes)} (${formatNumber(backup?.row_count || 0)} rows), code ${formatBytes(backup?.code_size_bytes)} (${formatNumber(backup?.code_file_count || 0)} files).`,
        'Backup uploaded'
      );
    } catch (err) {
      // A very long backup can outlive the HTTP request; the server keeps
      // going, so let the list (polled above) report the real outcome.
      const msg = err?.message || '';
      if (/already in progress/i.test(msg)) {
        toast.error(msg, 'Backup already running');
      } else if (/failed to fetch|network|timeout|gateway/i.test(msg)) {
        toast.info('The request timed out, but the backup may still be running. This list will update when it finishes.');
      } else {
        toast.error(msg || 'Backup failed.', 'Backup failed');
      }
    } finally {
      setCreating(false);
      loadBackups({ silent: true });
    }
  };

  const handleDownload = async (backup, part) => {
    setDownloading(`${backup.id}:${part}`);
    try {
      const info = await platformService.getBackupDownload(backup.id, part);
      if (info?.type === 'url' && info.url) {
        // Presigned S3 URL, valid for 15 minutes.
        window.location.href = info.url;
      } else {
        const blob = await platformService.fetchBackupFile(backup.id, part);
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = info?.file_name || (part === 'code' ? backup.code_file_name : backup.file_name);
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
      }
    } catch (err) {
      toast.error(err.message || 'Failed to download backup.');
    }
    setDownloading(null);
  };

  const handleDelete = async (backup) => {
    const ok = await confirm({
      title: `Delete backup #${backup.id}?`,
      message:
        `This permanently deletes the backup from ${formatDateTime(backup.started_at)} ` +
        '(database and code files) from storage, and removes it from this list. This cannot be undone.',
      confirmLabel: 'Delete backup',
      danger: true,
    });
    if (!ok) return;

    setDeletingId(backup.id);
    try {
      await platformService.deleteBackup(backup.id);
      setBackups((prev) => prev.filter((b) => b.id !== backup.id));
      toast.success(`Backup #${backup.id} deleted.`);
    } catch (err) {
      toast.error(err.message || 'Failed to delete backup.');
      loadBackups({ silent: true });
    }
    setDeletingId(null);
  };

  const lastGood = backups.find((b) => b.status === 'COMPLETED');
  const completedCount = backups.filter((b) => b.status === 'COMPLETED').length;

  return (
    <div className="space-y-6 animate-in fade-in duration-300">
      <div className="flex flex-col gap-4 border-b border-border/60 pb-6 md:flex-row md:items-center md:justify-between">
        <div>
          <h2 className="text-3xl font-bold text-text-primary tracking-tight font-display">Backups</h2>
          <p className="text-text-secondary text-sm mt-1">
            Each backup is one private folder on S3 with the full database and the deployed code (including .env). Take one before every production deployment.
          </p>
        </div>
        <div className="flex shrink-0 items-center gap-2 whitespace-nowrap">
          <Button variant="outline" onClick={() => loadBackups()} disabled={loading}>
            <RefreshCw className={`h-4 w-4 mr-2 ${loading ? 'animate-spin' : ''}`} /> Refresh
          </Button>
          <Button onClick={handleCreate} loading={creating} disabled={anyRunning}>
            {!creating && <DatabaseBackup className="h-4 w-4 mr-2" />}
            {anyRunning ? 'Backup in progress…' : 'Create backup now'}
          </Button>
        </div>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
        <Card className="shadow-sm border border-border bg-surface rounded-2xl">
          <CardContent className="p-6 flex items-center gap-4">
            <div className="p-3.5 bg-primary/10 text-primary rounded-2xl">
              <ShieldCheck className="h-6 w-6" />
            </div>
            <div className="min-w-0">
              <p className="text-text-muted text-[11px] font-bold uppercase tracking-wider">Last successful backup</p>
              <p className="text-lg font-bold text-text-primary mt-1 font-display truncate">
                {lastGood ? formatDateTime(lastGood.completed_at || lastGood.started_at) : 'Never'}
              </p>
            </div>
          </CardContent>
        </Card>
        <Card className="shadow-sm border border-border bg-surface rounded-2xl">
          <CardContent className="p-6 flex items-center gap-4">
            <div className="p-3.5 bg-primary/10 text-primary rounded-2xl">
              <HardDrive className="h-6 w-6" />
            </div>
            <div>
              <p className="text-text-muted text-[11px] font-bold uppercase tracking-wider">Last backup size</p>
              <p className="text-3xl font-bold text-text-primary mt-1 font-display">
                {lastGood ? formatBytes(Number(lastGood.size_bytes || 0) + Number(lastGood.code_size_bytes || 0)) : '—'}
              </p>
            </div>
          </CardContent>
        </Card>
        <Card className="shadow-sm border border-border bg-surface rounded-2xl">
          <CardContent className="p-6 flex items-center gap-4">
            <div className="p-3.5 bg-primary/10 text-primary rounded-2xl">
              <Cloud className="h-6 w-6" />
            </div>
            <div>
              <p className="text-text-muted text-[11px] font-bold uppercase tracking-wider">Completed backups</p>
              <p className="text-3xl font-bold text-text-primary mt-1 font-display">{completedCount}</p>
            </div>
          </CardContent>
        </Card>
      </div>

      <Card className="shadow-sm border border-border bg-surface rounded-2xl overflow-hidden">
        {loading && backups.length === 0 ? (
          <div className="py-12 text-center text-xs text-text-muted">Loading backups&hellip;</div>
        ) : backups.length === 0 ? (
          <div className="py-16 text-center text-text-muted text-sm flex flex-col items-center gap-2 justify-center">
            <DatabaseBackup className="h-8 w-8 text-text-muted" />
            <span>No backups yet. Click &ldquo;Create backup now&rdquo; to take the first one.</span>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>#</TableHead>
                  <TableHead>Started</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead>Database</TableHead>
                  <TableHead className="whitespace-nowrap">Code + .env</TableHead>
                  <TableHead>Duration</TableHead>
                  <TableHead>Taken by</TableHead>
                  <TableHead numeric>Action</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {backups.map((b) => (
                  <TableRow key={b.id}>
                    <TableCell className="font-bold text-text-primary">{b.id}</TableCell>
                    <TableCell className="text-xs whitespace-nowrap">{formatDateTime(b.started_at)}</TableCell>
                    <TableCell>
                      <div className="flex flex-col items-start gap-1">
                        <StatusBadge status={b.status} />
                        {b.status === 'FAILED' && b.error_message && (
                          <span className="text-[11px] text-red-600 max-w-xs line-clamp-2" title={b.error_message}>
                            {b.error_message}
                          </span>
                        )}
                      </div>
                    </TableCell>
                    <TableCell className="text-xs whitespace-nowrap">
                      {b.has_database ? (
                        <div className="flex flex-col">
                          <span className="font-semibold text-text-primary">{formatBytes(b.size_bytes)}</span>
                          <span className="text-text-muted">{b.table_count} tables · {formatNumber(b.row_count || 0)} rows</span>
                        </div>
                      ) : '—'}
                    </TableCell>
                    <TableCell className="text-xs whitespace-nowrap">
                      {b.has_code ? (
                        <div className="flex flex-col">
                          <span className="font-semibold text-text-primary">{formatBytes(b.code_size_bytes)}</span>
                          <span className="text-text-muted">{formatNumber(b.code_file_count || 0)} files</span>
                        </div>
                      ) : b.status === 'COMPLETED' ? <span className="text-text-muted" title="Taken before code backups were added">Not included</span> : '—'}
                    </TableCell>
                    <TableCell className="text-xs">{formatDuration(b.started_at, b.completed_at)}</TableCell>
                    <TableCell className="text-xs whitespace-nowrap">
                      {b.triggered_by_name || (b.trigger_source === 'CRON' ? 'Scheduled' : '—')}
                      {b.storage_driver === 'local' && (
                        <span className="ml-2 rounded bg-secondary px-1.5 py-0.5 text-[10px] font-bold text-text-muted" title="Stored on server disk (S3 not configured)">
                          LOCAL
                        </span>
                      )}
                    </TableCell>
                    <TableCell numeric>
                      <div className="flex items-center justify-end gap-1.5">
                        <Button
                          variant="outline"
                          size="sm"
                          disabled={b.status !== 'COMPLETED' || !b.has_database}
                          loading={downloading === `${b.id}:database`}
                          onClick={() => handleDownload(b, 'database')}
                          title={b.has_database ? `Download ${b.file_name}` : 'Not available'}
                        >
                          {downloading !== `${b.id}:database` && <Database className="h-3.5 w-3.5 mr-1.5" />}
                          Database
                        </Button>
                        <Button
                          variant="outline"
                          size="sm"
                          disabled={b.status !== 'COMPLETED' || !b.has_code}
                          loading={downloading === `${b.id}:code`}
                          onClick={() => handleDownload(b, 'code')}
                          title={b.has_code ? `Download ${b.code_file_name}` : 'Not available'}
                        >
                          {downloading !== `${b.id}:code` && <FileCode2 className="h-3.5 w-3.5 mr-1.5" />}
                          Code
                        </Button>
                        <Button
                          variant="destructive-outline"
                          size="sm"
                          disabled={b.status === 'RUNNING'}
                          loading={deletingId === b.id}
                          onClick={() => handleDelete(b)}
                          title="Delete backup"
                          aria-label={`Delete backup ${b.id}`}
                        >
                          {deletingId !== b.id && <Trash2 className="h-3.5 w-3.5" />}
                        </Button>
                      </div>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )}
      </Card>

      <p className="text-xs text-text-muted">
        Restore: database with{' '}
        <code className="rounded bg-secondary px-1.5 py-0.5">gunzip &lt; database.sql.gz | mysql -u USER -p DBNAME</code>
        , code with{' '}
        <code className="rounded bg-secondary px-1.5 py-0.5">tar -xzf code.tar.gz -C &lt;webroot&gt;</code>
        . The code archive contains live credentials (.env); keep it private. Download links expire after 15 minutes.
      </p>
    </div>
  );
}
