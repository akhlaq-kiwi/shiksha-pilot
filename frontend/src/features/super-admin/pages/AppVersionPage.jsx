import React, { useState, useEffect, useCallback } from 'react';
import { TabletSmartphone, RefreshCw, ShieldAlert, BellRing, Rocket, ExternalLink } from 'lucide-react';
import { Card, CardContent } from '../../../common/ui/card';
import { Table, TableHeader, TableRow, TableHead, TableBody, TableCell } from '../../../common/ui/table';
import { Button } from '../../../common/ui/button';
import { Field } from '../../../common/ui/field';
import { Input, Textarea, Switch } from '../../../common/ui/input';
import { platformService } from '../../../common/services/platformService';
import { useToast } from '../../../common/components/Toast';
import { useConfirm } from '../../../common/components/ConfirmDialog';
import { formatDateTime } from '../../../common/utils/format';

const PLAY_URL = 'https://play.google.com/store/apps/details?id=com.shikshapilot.app';

/** Same rule as the server: version name numerically, then build number. */
function compareVersions(aName, aBuild, bName, bBuild) {
  const a = String(aName || '').split('.').map((n) => parseInt(n, 10) || 0);
  const b = String(bName || '').split('.').map((n) => parseInt(n, 10) || 0);
  for (let i = 0; i < Math.max(a.length, b.length); i++) {
    const x = a[i] || 0;
    const y = b[i] || 0;
    if (x !== y) return x < y ? -1 : 1;
  }
  return Math.sign((Number(aBuild) || 0) - (Number(bBuild) || 0));
}

function ModeBadge({ force }) {
  return force ? (
    <span className="inline-flex items-center gap-1 rounded-full bg-red-500/10 px-2.5 py-1 text-[11px] font-bold text-red-700 dark:text-red-400">
      <ShieldAlert className="h-3 w-3" /> Force update
    </span>
  ) : (
    <span className="inline-flex items-center gap-1 rounded-full bg-sky-500/10 px-2.5 py-1 text-[11px] font-bold text-sky-700 dark:text-sky-400">
      <BellRing className="h-3 w-3" /> Optional
    </span>
  );
}

const emptyForm = { version_name: '', build_number: '', force_update: false, update_url: PLAY_URL, release_notes: '' };

export default function AppVersionPage() {
  const toast = useToast();
  const confirm = useConfirm();
  const [current, setCurrent] = useState(null);
  const [history, setHistory] = useState([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [errors, setErrors] = useState({});

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const data = await platformService.getAppVersion('android');
      setCurrent(data?.current || null);
      setHistory(Array.isArray(data?.history) ? data.history : []);
      if (data?.current) {
        setForm({
          version_name: data.current.version_name,
          build_number: String(data.current.build_number),
          force_update: !!data.current.force_update,
          update_url: data.current.update_url || PLAY_URL,
          release_notes: data.current.release_notes || '',
        });
      }
    } catch (err) {
      toast.error(err.message || 'Failed to load the app version.');
    }
    setLoading(false);
  }, [toast]);

  useEffect(() => {
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const set = (key) => (e) => {
    const value = e && e.target ? e.target.value : e;
    setForm((f) => ({ ...f, [key]: value }));
    setErrors((er) => ({ ...er, [key]: undefined }));
  };

  const unchanged =
    current &&
    form.version_name.trim() === current.version_name &&
    Number(form.build_number) === current.build_number &&
    form.force_update === !!current.force_update &&
    form.update_url.trim() === (current.update_url || '') &&
    form.release_notes.trim() === (current.release_notes || '');

  const cmp = current ? compareVersions(form.version_name.trim(), form.build_number, current.version_name, current.build_number) : 1;

  const handleSubmit = async (e) => {
    e.preventDefault();
    const errs = {};
    if (!/^\d{1,4}(\.\d{1,4}){0,3}$/.test(form.version_name.trim())) errs.version_name = 'Use numbers and dots, e.g. 1.0.1';
    if (!/^\d+$/.test(String(form.build_number).trim()) || Number(form.build_number) < 1) errs.build_number = 'Whole number, 1 or more';
    if (!/^(https|market):\/\//i.test(form.update_url.trim())) errs.update_url = 'Must start with https://';
    if (Object.keys(errs).length) {
      setErrors(errs);
      return;
    }

    const label = `${form.version_name.trim()} (build ${form.build_number})`;
    let message;
    if (cmp < 0) {
      message = `${label} is lower than the current ${current.version_name} (build ${current.build_number}). Use this only to roll back a version you published by mistake: users already on a higher version will not be asked to do anything.`;
    } else if (form.force_update) {
      message = `Every user on an older app than ${label} will be blocked until they update from the store. Only publish this AFTER the new build is live on the Play Store, or users will be stuck.`;
    } else {
      message = `Users on an older app than ${label} will see an update prompt they can dismiss. Make sure the build is live on the Play Store first.`;
    }
    const ok = await confirm({
      title: form.force_update ? 'Publish a FORCED update?' : 'Publish this version?',
      message,
      confirmLabel: form.force_update ? 'Force update' : 'Publish',
      danger: form.force_update,
    });
    if (!ok) return;

    setSaving(true);
    try {
      await platformService.publishAppVersion({
        platform: 'android',
        version_name: form.version_name.trim(),
        build_number: Number(form.build_number),
        force_update: form.force_update,
        update_url: form.update_url.trim(),
        release_notes: form.release_notes.trim(),
      });
      toast.success(`Android app version set to ${label}.`, 'Version published');
      await load();
    } catch (err) {
      if (err?.data?.errors) setErrors(err.data.errors);
      toast.error(err.message || 'Failed to update the app version.');
    }
    setSaving(false);
  };

  return (
    <div className="space-y-6 animate-in fade-in duration-300">
      <div className="flex flex-col gap-4 border-b border-border/60 pb-6 md:flex-row md:items-center md:justify-between">
        <div>
          <h2 className="text-3xl font-bold text-text-primary tracking-tight font-display">App Version</h2>
          <p className="text-text-secondary text-sm mt-1">
            The latest Android app version. Apps older than this show an update popup on launch; with force update on, they cannot be used until updated.
          </p>
        </div>
        <Button variant="outline" onClick={load} disabled={loading}>
          <RefreshCw className={`h-4 w-4 mr-2 ${loading ? 'animate-spin' : ''}`} /> Refresh
        </Button>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
        <Card className="shadow-sm border border-border bg-surface rounded-2xl">
          <CardContent className="p-6 flex items-center gap-4">
            <div className="p-3.5 bg-primary/10 text-primary rounded-2xl">
              <TabletSmartphone className="h-6 w-6" />
            </div>
            <div>
              <p className="text-text-muted text-[11px] font-bold uppercase tracking-wider">Current version</p>
              <p className="text-3xl font-bold text-text-primary mt-1 font-display">{current ? current.version_name : '—'}</p>
            </div>
          </CardContent>
        </Card>
        <Card className="shadow-sm border border-border bg-surface rounded-2xl">
          <CardContent className="p-6 flex items-center gap-4">
            <div className="p-3.5 bg-primary/10 text-primary rounded-2xl">
              <Rocket className="h-6 w-6" />
            </div>
            <div>
              <p className="text-text-muted text-[11px] font-bold uppercase tracking-wider">Build number</p>
              <p className="text-3xl font-bold text-text-primary mt-1 font-display">{current ? current.build_number : '—'}</p>
            </div>
          </CardContent>
        </Card>
        <Card className="shadow-sm border border-border bg-surface rounded-2xl">
          <CardContent className="p-6 flex items-center gap-4">
            <div className="p-3.5 bg-primary/10 text-primary rounded-2xl">
              <ShieldAlert className="h-6 w-6" />
            </div>
            <div className="min-w-0">
              <p className="text-text-muted text-[11px] font-bold uppercase tracking-wider">Update mode</p>
              <div className="mt-2">{current ? <ModeBadge force={current.force_update} /> : '—'}</div>
              {current && (
                <p className="text-xs text-text-muted mt-1.5 truncate">
                  {formatDateTime(current.created_at)}{current.created_by_name ? ` by ${current.created_by_name}` : ''}
                </p>
              )}
            </div>
          </CardContent>
        </Card>
      </div>

      <Card className="shadow-sm border border-border bg-surface rounded-2xl">
        <CardContent className="p-6">
          <h3 className="text-lg font-bold text-text-primary font-display">Change version</h3>
          <p className="text-sm text-text-secondary mt-1 mb-5">
            Upload the new build to the Play Store first, then enter its version name and build (version code) here.
          </p>
          <form onSubmit={handleSubmit} className="grid grid-cols-1 md:grid-cols-2 gap-5">
            <Field label="Version name" required error={errors.version_name} description="As shown in the Play Store, e.g. 1.0.1">
              <Input value={form.version_name} onChange={set('version_name')} placeholder="1.0.1" disabled={loading || saving} />
            </Field>
            <Field label="Build number" required error={errors.build_number} description="The Play version code of that build, e.g. 9">
              <Input type="number" min="1" value={form.build_number} onChange={set('build_number')} placeholder="9" disabled={loading || saving} />
            </Field>
            <Field label="Update link" required error={errors.update_url} description="Where the Update button sends users" className="md:col-span-2">
              <Input value={form.update_url} onChange={set('update_url')} disabled={loading || saving} />
            </Field>
            <Field label="Message shown in the popup" optional error={errors.release_notes} className="md:col-span-2">
              <Textarea
                rows={3}
                value={form.release_notes}
                onChange={set('release_notes')}
                placeholder="What's new, e.g. Faster attendance and bug fixes."
                maxLength={2000}
                disabled={loading || saving}
              />
            </Field>
            <div className="md:col-span-2 rounded-xl border border-border p-4 flex items-start justify-between gap-4">
              <div>
                <p className="font-semibold text-text-primary text-sm">Force update</p>
                <p className="text-xs text-text-muted mt-0.5">
                  {form.force_update
                    ? 'On: older apps show a popup that cannot be closed, so users must update to continue.'
                    : 'Off: older apps show a popup with "Later", so users can keep using the app.'}
                </p>
              </div>
              <Switch
                checked={form.force_update}
                onCheckedChange={(v) => setForm((f) => ({ ...f, force_update: v }))}
                disabled={loading || saving}
                label="Force update"
              />
            </div>
            <div className="md:col-span-2 flex items-center justify-end gap-3">
              {cmp < 0 && !unchanged && (
                <span className="text-xs font-semibold text-amber-700 dark:text-amber-400">Lower than the current version (rollback)</span>
              )}
              <Button type="submit" loading={saving} disabled={loading || unchanged}>
                {form.force_update ? 'Publish forced update' : 'Publish version'}
              </Button>
            </div>
          </form>
        </CardContent>
      </Card>

      <Card className="shadow-sm border border-border bg-surface rounded-2xl overflow-hidden">
        <div className="px-6 pt-5 pb-3">
          <h3 className="text-lg font-bold text-text-primary font-display">History</h3>
        </div>
        {history.length === 0 ? (
          <div className="py-10 text-center text-xs text-text-muted">{loading ? 'Loading…' : 'No changes yet.'}</div>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Version</TableHead>
                  <TableHead>Build</TableHead>
                  <TableHead>Mode</TableHead>
                  <TableHead>Message</TableHead>
                  <TableHead>Changed</TableHead>
                  <TableHead>By</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {history.map((h, i) => (
                  <TableRow key={h.id}>
                    <TableCell className="font-semibold">
                      {h.version_name}
                      {i === 0 && <span className="ml-2 rounded-full bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-700 dark:text-emerald-400">LIVE</span>}
                    </TableCell>
                    <TableCell>{h.build_number}</TableCell>
                    <TableCell><ModeBadge force={h.force_update} /></TableCell>
                    <TableCell className="max-w-xs truncate text-text-secondary" title={h.release_notes || ''}>
                      {h.release_notes || '—'}
                    </TableCell>
                    <TableCell className="whitespace-nowrap">{formatDateTime(h.created_at)}</TableCell>
                    <TableCell>{h.created_by_name || 'System'}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )}
        {current?.update_url && (
          <div className="px-6 py-3 border-t border-border text-xs text-text-muted">
            Update link:{' '}
            <a href={current.update_url} target="_blank" rel="noopener noreferrer" className="text-primary inline-flex items-center gap-1 hover:underline">
              {current.update_url} <ExternalLink className="h-3 w-3" />
            </a>
          </div>
        )}
      </Card>
    </div>
  );
}
