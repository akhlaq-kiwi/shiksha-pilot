# Production Release Checklist — `qa` → `master`

**Scope:** 84 commits / 220 files since last prod release (`19bbf5d`, 2026-10-10). 18 new migrations (040–057).
**Already verified:** backend PHP lint passes on `origin/qa`; frontend production build passes; no new env vars / `VITE_` vars; no composer/npm dependency changes.

Mark each item `[x]` when done and note the commit hash.

---

## 🔴 Blockers — fix before deploying

### [~] B1. Gmail app password committed to a PUBLIC repo — code fixed, manual steps pending
- **Where:** `.github/workflows/deploy-production.yml`, `.github/workflows/deploy-qa.yml` (added in `7f5a15a`, 2026-10-20) **and** `backend/src/Domain/SchoolAdmin/Services/SmtpMailer.php` (3 hardcoded copies).
- **Risk:** Anyone can read the password for `shikshapilot@gmail.com` and send mail as you. It stays in git history even after removal.
- **Code changes (done, not yet committed):**
  - [x] `SmtpMailer.php`: removed hardcoded password and `bilalnashi` override; credentials come only from `SMTP_USER` / `SMTP_PASS` env (throws a clear error if missing).
  - [x] Both deploy workflows: removed fallback; deploy now **fails fast** if `*_SMTP_USER` / `*_SMTP_PASS` secrets are empty.
  - [x] `docker-compose.yml`: backend gets `SMTP_USER` / `SMTP_PASS` from a git-ignored root `.env` for local dev.
- **Manual steps (you):**
  - [x] Revoke the leaked app password: Google account → Security → 2-Step Verification → App passwords. Generate a new one.
  - [x] GitHub → Settings → Environments → `production` → set `PROD_SMTP_USER=shikshapilot@gmail.com`, `PROD_SMTP_PASS=<new>`.
  - [x] Same for QA: `QA_SMTP_USER`, `QA_SMTP_PASS` (whichever environment/repo scope deploy-qa uses).
  - [ ] Local dev: create root `.env` with `SMTP_USER=...` / `SMTP_PASS=...`, then `docker compose up -d backend`.
  - [ ] Commit + push to `qa`, run Deploy to QA, and confirm an email sends (e.g. settlement email / OTP).
- **Note:** once deployed, QA/Prod were previously sending with the hardcoded password. After revoking it, email stops working on any server until it's redeployed with the new secret.
- **Commit:** `0aa7b07`

### [x] B2. Migration 057 could silently cascade-delete exam sub-tests and marks — fixed
- **Where:** `backend/src/Database/Migrations/057_fix_cbse_color_theme_template_ids.sql`, the `DELETE e FROM examinations ...` statement.
- **Risk (corrected):** `fk_examinations_parent` (migration 033) **is** `ON DELETE CASCADE`, so there is no FK error. But deleting an "empty" Quarterly/Half Yearly/Annual parent exam would silently delete all its child sub-tests, along with their papers and marks.
- **Fix (done):** added `AND NOT EXISTS (SELECT 1 FROM (SELECT DISTINCT parent_id FROM examinations WHERE parent_id IS NOT NULL) ch WHERE ch.parent_id = e.id)`.
- **Tested:** local MySQL 8.0.46 with fixture rows in a rolled-back transaction. An empty parent without children was deleted; an empty parent with a child was kept, and so was the child. No error 1093.
- **QA note:** QA already ran the *unguarded* 057, so the edit won't re-run there. If any QA exam sub-tests went missing after that deploy, this is the likely cause.
- **Commit:** `1239713`

### [x] B3. Mobile app defaults to the QA server
- **Where:** `app/lib/config.dart`: `kEnvBaseUrl` default is `https://qa.shikshapilot.com`; `.github/workflows/build-android.yml` doesn't pass `--dart-define=BASE_URL`.
- **Risk:** A Play Store release build would point production users at QA.
- **Fix (either or both):**
  - [x] Change default back to `https://app.shikshapilot.com`.
  - [x] Add `--dart-define=BASE_URL=https://app.shikshapilot.com` to `ARGS` in `build-android.yml`.
- **Commit:** `16562ad`
- **Note:** a QA APK now needs `--dart-define=BASE_URL=https://qa.shikshapilot.com` explicitly; without it, release builds go to production.

### [x] B4. Local branch out of date + uncommitted migration fixes
- **State:** local `qa` is 7 commits behind `origin/qa`. Uncommitted edits to 042, 043, 056 remove `ADD COLUMN IF NOT EXISTS`. That syntax is MariaDB-only and a syntax error (1064, not ignored) on MySQL 8. Without it, an existing column raises 1060, which the script ignores.
- **Fix:**
  ```bash
  git stash && git pull origin qa && git stash pop
  git commit -am "fix(db): use MySQL-portable ADD COLUMN in 042/043/056"
  git push origin qa
  ```
- **Commit:** `1239713` (branch fast-forwarded to origin/qa before fixes)

---

### [~] B5. CRITICAL: anyone could log in as Super Admin with a forged token — fixed in code, deploy pending
- **Was:** tokens were unsigned base64 JSON, and `authenticate()` skipped all DB checks when `id`/`pwd` were absent, taking `role` from the token. A hand-written `{"role":"SUPER_ADMIN"}` token got full access. In production since `5f76c5a` (2026-06-26).
- **Fix (done):**
  - [x] `TokenService`: tokens are now HS256 JWTs signed with `JWT_SECRET`. Algorithm pinned (no `alg:none`), constant-time signature check, expiry enforced. Refuses to start on qa/production without a 32+ char secret.
  - [x] `BaseController::authenticate()`: `id` + `pwd` required; user always loaded from DB; `role`, `school_id`, `phone`, `email` taken from DB, not the token.
  - [x] Deploy workflows fail if `PROD_JWT_SECRET` / `QA_JWT_SECRET` is missing or < 32 chars. `docker-compose.yml` + `backend/.env.example` pass `JWT_SECRET` for local dev.
- **Tested locally:** a real login works (web, browser). Rejected with 401: edited payload, `alg:none`, legacy unsigned token, other secret, expired, deactivated account, changed password. A correctly signed token claiming SUPER_ADMIN for a School Admin gets 403 (role comes from the DB). A forged token in the browser bounces to /login.
- **You:**
  - [ ] Make sure `PROD_JWT_SECRET` and `QA_JWT_SECRET` exist and are 32+ random chars (`openssl rand -hex 32`); use different values.
  - [ ] Expect everyone (web + mobile) to be logged out once after deploy.
- **Commit:** `b6f0f90`

---

## 🆕 New feature: Super Admin → Backups

### [ ] N1. Backups (database + code) to S3 from the Super Admin UI
- **What:** Super Admin → **Backups**. "Create backup now" makes one private S3 folder per backup with two parts. Each part is downloadable separately, and a backup can be deleted (removes both files and its history row; recorded in the platform audit log).
  ```
  <AWS_ROOT_FOLDER>/backups/YYYY/MM/<stamp>-<random>/database/shikshapilot-database-*.sql.gz
  <AWS_ROOT_FOLDER>/backups/YYYY/MM/<stamp>-<random>/code/shikshapilot-code-*.tar.gz
  ```
- **database part:** pure-PHP consistent-snapshot dump (no `mysqldump`/`exec`), gzip.
- **code part:** `api/` (src, vendor, config incl. Firebase JSON, public incl. on-disk uploads, **.env**) and, on the Hostinger layout, the built frontend (`index.html`, `assets/`, `.htaccess`). Laid out to extract straight into the web root. Includes `_RESTORE_README.txt`. `.tar.gz` via a pure-PHP writer (no ZipArchive needed).
- **Restore:** `gunzip < database.sql.gz | mysql -u USER -p DBNAME` and `tar -xzf code.tar.gz -C <webroot>`.
- **Security:** downloads use 15-minute presigned URLs; backup keys are refused by the media proxy; Super Admin only; one backup at a time (`GET_LOCK`). **The code archive contains live credentials (.env).**
- **Tested locally:**
  - DB restore byte-identical (89 tables).
  - Code archive extracts with GNU tar; `.env` keeps `600` permissions; long paths OK.
  - Hostinger layout simulated (frontend + .env captured).
  - S3 create/download/delete against a SigV4-validating gateway.
  - Delete removes both objects and the row.
  - 403 for non-Super-Admin.
  - Browser flow with no console errors.
- **Before prod:** check the bucket policy doesn't make `<root>/backups/*` or `<root>/db-backups/*` public. Optionally add an S3 lifecycle rule to expire old backups.
- **FOUND 2026-12-07 (open):** the bucket policy allows anonymous `GetObject` on backup objects (an unsigned HEAD on a prod backup returned 200). Anonymous listing is denied (403), so the 96-bit random folder name is the only protection. Fix: add a Deny statement for `<root>/backups/*` and `<root>/db-backups/*` (see the backup notes). Applies to the manual `~/domains/prod-backup.sh` backups and the Backups page.
- **Commits:** `c3bb210` (database backups)

### [ ] N2. Super Admin → App Version (update popup / force update)
- Super Admin sets the latest Android version (name + build number), force on/off, the store link, and a popup message. Each change is kept as history and written to the audit log.
- The app checks `GET /api/app/version` (public, no login) on launch and on every resume (at most every 15 min; always while a forced update is showing).
  - Optional update: popup with **Later** / **Update now**. "Later" hides it for 24 h for that build.
  - Forced update: popup cannot be closed; the back button is swallowed; it stays until the new build is installed.
  - Offline or older server: no popup (fails silently).
- Migration `061_create_app_versions.sql` seeds Android **1.0.0 build 8** (optional), so nobody is prompted on deploy.
- ⚠️ Only builds that include this code show the popup. The build currently on Play (1.0.0+8) never will, so ship one release with it (D9) before relying on it.
- ⚠️ Publish a new version in the admin only **after** that build is live on Play, especially with force on, or users are blocked with nothing to install.
- **Tested locally:** public check (older / same / newer build, bad platform), 401 without login, 403 for School Admin, validation errors, publish + history, frontend production build. Flutter 3.44: `flutter analyze` clean, widget tests `app/test/app_update_gate_test.dart` (optional + Later, forced: no Later, survives navigation, taps blocked, back swallowed). Not run on a device yet.

## 🟡 Should fix / be aware

### [x] W1. Cron scripts used server timezone, not IST
- **Where:** `cron_late_teachers_alert.php` (new), plus pre-existing `cron_financial_reports.php` and `process_penalty.php`. None call `App::create()`, which is where `Asia/Kolkata` is set.
- **Risk:** On a UTC server, late-teacher alerts fire ~5.5 h late; financial report / penalty day boundaries can drift.
- **Fix (done):** `date_default_timezone_set('Asia/Kolkata');` at the top of all three scripts.
- **Commit:** `a53dd2f`

### [ ] W2. Irreversible data migrations: back up first
| Migration | Effect |
|---|---|
| 040 | Truncates 15-digit `receipt_no` to 12 digits (fee_payments, additional_fee_payments, history) |
| 041 | Rewrites `collected_by` to `'ADMIN'` (matches `LIKE '%admin%'`, NULL, empty) |
| 050 | Drops `uq_users_email` unique index (emails can now be shared) |
| 054 | Deletes `modern`/`traditional`/`primary_compact` templates, repoints schools & academic years to id 2 |
| 057 | Deletes empty Quarterly/Half Yearly/Annual exams (cascades to marks/papers/seating/etc.) |

Covered by deployment step D3 (backup).

### [ ] W3. Edited, already-applied migrations (002, 023, 025)
- These won't re-run in prod. The only one that matters is the `additional_fee_payment_history.academic_year_id` column added to 023. Prod code already uses it, and `SchoolAdminService` self-heals it at runtime. Confirm with pre-flight query P4.
- **Follow-up (optional):** stop editing applied migrations; add new numbered ones instead.

### [x] W4. No automatic rollback in the deploy workflow
- Was: the workflow deleted `api_old` **before** running migrations, so a migration failure left nothing to roll back to.
- Fixed (production only): the previous backend is kept in `api_old/` until the next deploy, with a deny-all `.htaccess` so the old (forgeable-token) code is not reachable from the web. Deny rule tested on Hostinger: 403 for files, folder and API paths.
- Decided 2026-12-09: no side-by-side `api_v1`. Installed apps keep using `/api` (no routes removed: 296 old routes all present, 70 added); they only have to log in again once (B5).

### [ ] W5. Android: new `RECORD_AUDIO` permission + lint disabled
- Play Console may need an updated permissions / data-safety declaration.
- `build.gradle.kts` sets `abortOnError = false` / `checkReleaseBuilds = false`. Consider reverting once the app builds cleanly.

### [ ] W6. Hardcoded dev IPs in app code (low priority)
- `app/lib/screens/home_screen.dart` (and others) check for `10.22.6.71` / `10.155.82.71`; `config.dart` references `10.144.32.71`. Debug-only fallbacks, harmless in release, but worth cleaning up.

---

## ✅ Deployment steps

### [ ] D1. Fix blockers B1–B4, redeploy QA, smoke-test
- [x] QA deployed at `dd55d88` (run 48303057195, success).
- [x] Server checks (2026-12-09): `APP_ENV=qa`, JWT_SECRET 63 chars, SMTP user/pass set, migrations through `061_*` applied, a backup completed.
- [x] Security checks: forged unsigned token → 401, `alg:none` token → 401, Super Admin endpoints without a token → 401, `/api/.env` → 403.
- [ ] Manual (you): login for every role, the feature list below, and one email (B1).
- ℹ️ QA `app_versions` is set to 1.0.0 build 8 **forced** (from your testing). Harmless for build 8; set it back to optional when done.
Actions → **Deploy to QA**. Test: fees portal / fee collector role, report cards (template preview, color themes, remarks), timetable, test series, leave notifications (principal only), app lock / PIN reset OTP, Principal delegated web menus & classes access.

### [x] D2. Pre-flight queries on the PRODUCTION DB
```sql
-- P1: engine/version
SELECT VERSION();

-- P2: last applied migrations (expect up to 039_*)
SELECT migration_name FROM migrations ORDER BY id DESC LIMIT 3;

-- P3: id 2 must be cbse_classic (054/057 hardcode id = 2)
SELECT id, code FROM report_card_templates;

-- P4: must return a row
SHOW COLUMNS FROM additional_fee_payment_history LIKE 'academic_year_id';

-- P5: parents 057 would have cascade-deleted (informational; guarded by B2 fix)
SELECT COUNT(*) FROM examinations e
LEFT JOIN examination_papers ep ON ep.exam_id = e.id
WHERE e.parent_id IS NULL AND ep.id IS NULL
  AND e.name IN ('Quarterly Examination','Half Yearly Examination','Annual Examination')
  AND (e.template_code IN ('','modern') OR e.template_code IS NULL)
  AND EXISTS (SELECT 1 FROM examinations c WHERE c.parent_id = e.id);

-- P6: rows that 040 will change
SELECT COUNT(*) FROM fee_payments WHERE LENGTH(receipt_no) = 15;
```
Results (2026-12-09): P1 `12.3.4-MariaDB` | P2 up to `039_*` ✓ | P3 id 2 = `cbse_classic` ✓ | P4 present ✓ | P5 `0` ✓ | P6 `2` rows (040 reformats 2 receipt numbers)
- Prod `.env` today: `APP_ENV=production`, JWT_SECRET 64 chars, SMTP set (the deploy rewrites `.env` from the `PROD_*` secrets).

### [ ] D3. Backup
- [ ] Super Admin → Backups → **Create backup now** (once N1 is deployed), and download a copy
- [ ] Full DB dump of production
- [ ] Copy of `$PROD_REMOTE_PATH` (incl. `api/.env`, `api/config/firebase-service-account.json`, `api/public/uploads`)

### [ ] D4. PR `qa` → `master`, review, merge
(`master` only has merge commits not in `qa`, so no conflicts are expected.)

### [ ] D5. Run production deploy
Actions → **Deploy to Production** → "Use workflow from: `master`" → type `deploy`. Prefer outside school hours.

### [ ] D6. Verify migration output
Each of 040–057 shows `✓ Done` or `skipped`, and the run ends with `All migrations completed successfully.`

### [ ] D7. Add cron jobs (Hostinger hPanel → Cron Jobs)
Both scripts skip if already sent today, so running every 15 min is safe. (Timezone is now set in the scripts; `-d date.timezone=...` is kept as a harmless belt-and-braces.)
```
*/15 * * * *  php -d date.timezone=Asia/Kolkata <REMOTE_PATH>/api/src/Database/cron_late_teachers_alert.php
*/15 * * * *  php -d date.timezone=Asia/Kolkata <REMOTE_PATH>/api/src/Database/cron_fee_reminder_due_today.php
```

### [ ] D8. Production smoke test
- [ ] Login for each role (Super Admin, School Admin, Principal web login with menu permissions, Teacher, Student/Parent, Fee Collector)
- [ ] Fee collection + receipt number format
- [ ] Report card print + template preview
- [ ] Financial Report Excel export (Deposit By / Added By, Expenses sheet)
- [ ] Push notifications
- [ ] Media upload & view (S3)
- [ ] Settlement email sends

### [ ] D9. Mobile release (after B3)
Actions → **Build Android**, build number **> last uploaded to Play** (pubspec is `1.0.0+8`). Update Play Console permission declaration for `RECORD_AUDIO` (W5).
- This is the first build with the update popup (N2). After it is live on Play, set Super Admin → App Version to its version/build (optional, or force to move everyone over).

---

## ↩️ Rollback plan
1. Fast code rollback (seconds), on the server:
   ```bash
   cd ~/domains/app.shikshapilot.com/public_html
   mv api api_failed && mv api_old api && mv api/.htaccess.orig api/.htaccess
   ```
   (`api_old/.htaccess` is the deploy's deny-all file; the real one is kept as `.htaccess.orig`.) Or re-run **Deploy to Production** from previous master commit `19bbf5d`.
2. Restore the D3 DB dump. The migrations can't be undone, so the old code alone isn't enough.
3. Restore `api/public/uploads` if affected.
