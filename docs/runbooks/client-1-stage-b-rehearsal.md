# Runbook: Client #1 Stage B rehearsal (real-data copy)

**Status: PREPARED — NOT RUN.** Every result field below stays NOT RUN until real rehearsal evidence exists.

**For:**
- the database administrator / infrastructure, who carry it out;
- the release owner, who approves;
- engineering, who reviews the evidence.

**Validates:**
- the repair: migration `2026_09_25_135221_grant_phase_four_permissions`, md5 `9702d457a5fdc3ea175cd0f5967d46b8`, commit `e3c5ad2`;
- the Stage A record: `d94ebbb`, `docs/client-1-migration-repair-report.md` §21.

**Owner decisions:** `docs/client-1-stage-b-decision-register.md`.

**This rehearsal does not authorise the production migration.** A completed rehearsal produces evidence. Production continuation (report §18 step 8) is a separate decision, recorded in §11.

---

## 0. Ground rules

1. **Production stays frozen** at its failed point (81 migrations; report §18 step 1). Nothing in this runbook connects to Client #1 production, writes to it, or runs a migration against it.
2. **Never in Git, a ticket, the report or an AI prompt:** credentials, `APP_KEY`, secrets, connection strings, personal data. Evidence files hold counts, checksums, migration names, role names and record ids only. They are kept in the DBA's access-controlled evidence store, not in the repository.
3. **No improvised repair.**
   - No edits to the `migrations` table.
   - No creating, renaming or deleting roles or permissions by hand.
   - No skipped migration.
   - No re-running a failed step "to see".
   - On any stop condition (§8): stop, keep everything, report.
4. **Check identity before every write** (§2.4).
5. Steps are in order. A step that fails stops the rehearsal.

## 1. Required inputs

| Id | Input | Supplied by | Form / how | Status |
|---|---|---|---|---|
| IN-01 | Client #1 database backup in the failed state | DBA | Taken with the application in maintenance. `mysqldump --single-transaction --routines --triggers --hex-blob <db>` (keep the default `--tz-utc`), then gzip. Record the start and end time (UTC), size and sha256 | NOT RUN |
| IN-02 | Matching storage-volume backup | DBA / infrastructure | Archive of the application's `storage/app` (private and public), taken in the same maintenance window as IN-01. Include a manifest: `find storage/app -type f -print0 \| sort -z \| xargs -0 sha256sum > storage-manifest.txt`. Record the time, size, archive sha256 and manifest sha256 | NOT RUN |
| IN-03 | Source database engine | DBA | `SELECT @@version, @@character_set_server, @@collation_server, @@global.time_zone, @@system_time_zone;` and the database's default charset and collation (`information_schema.schemata`) | NOT RUN |
| IN-04 | Source release fingerprint | DBA / release owner | The commit or image actually deployed (deployment record, image tag, or `git rev-parse HEAD` in the deploy directory) and the sha256 of its `composer.lock`. If unknown, record **UNKNOWN** (report §17.4) | NOT RUN |
| IN-05 | Migration status and failed state | DBA | `SELECT id, migration, batch FROM migrations ORDER BY id;`. Expected: 81 rows; last `2026_09_25_134640_add_pipeline_columns_to_recruitment_tables`; 76–81 in batch 2; `2026_09_25_135221_…` absent | NOT RUN |
| IN-06 | Release to rehearse | Release owner (decision D5) | The exact commit to be deployed. It must contain the repaired migration (md5 `9702d457…`). If it is not `e3c5ad2`/`d94ebbb`, the Stage A regression (report §14–§16) is re-run on it first | NOT RUN |
| IN-07 | `TENANT_ONE_*` values | Owner, supplied securely to the DBA | `TENANT_ONE_SLUG`, `TENANT_ONE_NAME` (or `APP_COMPANY_NAME`), `TENANT_ONE_LEGAL_NAME`, `TENANT_ONE_TIMEZONE`, `TENANT_ONE_LOCALE`, `TENANT_ONE_CURRENCY`, `TENANT_ONE_COUNTRY`. An unset value falls back silently to a default (report §17.7) | NOT RUN |
| IN-08 | `DB_TIMEZONE` | Owner (decision D4) | Must give the same session offset as the source (IN-03) | NOT RUN |
| IN-09 | Tenant #1 owner mapping | Owner (decision D1) | The person to own Tenant #1: their login email, given to the DBA privately | NOT RUN |
| IN-10 | `APP_KEY` and `APP_PREVIOUS_KEYS` | DBA, from the production secret source | Never copied into the repository or a ticket. Without them encrypted columns are unreadable and `ops:verify-integrity` fails, correctly (`backup-restore-verification.md` §0) | NOT RUN |

## 2. Isolation

1. **Host.** An isolated host running MySQL 8.4, the same major and minor version as IN-03 where possible, with its own storage. Dedicated, rehearsal-only accounts:
   - `rehearsal_rw` for restore and migration;
   - `rehearsal_ro` for the checks (`SELECT` only).
2. **Network.** The rehearsal host must not reach Client #1's production database or application, nor any outbound service. Infrastructure applies a deny rule and proves it with a connection attempt from the rehearsal host to the production database port. Evidence: the refused or timed-out result. The production host name stays in the private evidence store.
3. **Silent application** (`backup-restore-verification.md` §0):

   | Setting | Value |
   |---|---|
   | `APP_ENV` | `staging` |
   | `APP_URL` | the rehearsal URL |
   | `MAIL_MAILER` | `log` |
   | `QUEUE_CONNECTION` | `database`; no worker and no scheduler is started |
   | `COMMUNICATIONS_EMAIL_PROVIDER`, `COMMUNICATIONS_SMS_PROVIDER`, `COMMUNICATIONS_WHATSAPP_PROVIDER` | Email stays `mail` (which only logs, because `MAIL_MAILER=log`). SMS and WhatsApp keep their defaults (`twilio`, `whatsapp_cloud`) but with empty credentials (next row), so nothing can be sent. The network deny in point 2 is the backstop |
   | `TWILIO_*`, `WHATSAPP_CLOUD_*`, `ZOOM_*`, Google/Microsoft calendar credentials | empty |
   | `GEMINI_API_KEY`, `OPENAI_API_KEY` | empty (AI off) |
   | `PLATFORM_NOTIFY_EMAIL` | a rehearsal mailbox, or empty |
   | `DB_*` | the rehearsal server, `rehearsal_rw` |
   | `DB_TIMEZONE` | IN-08 |
   | `TENANT_ONE_*` | IN-07 |
   | `APP_KEY` / `APP_PREVIOUS_KEYS` | IN-10 |

4. **Identity before every write.** Before any command that writes, and recorded in the step log:
   ```
   php artisan config:show database.connections.mysql.host
   php artisan config:show database.connections.mysql.database
   mysql -h <rehearsal host> -u rehearsal_ro -p -N -e "SELECT @@hostname, @@port, DATABASE()" <database>
   ```
   - Never print the whole connection array: it includes the password.
   - The values must equal the rehearsal identity recorded in §3. Any mismatch: stop.
5. **Databases** on the rehearsal server:

   | Database | Purpose |
   |---|---|
   | `c1b_before` | Restore of IN-01. Never migrated; the reference |
   | `c1b_rehearsal` | Restore of IN-01; migrated |
   | `c1b_restore_check` | The recovery drill (§7) |

6. **Storage.** IN-02 is restored to the rehearsal application's `storage/app` and to nothing else.

## 3. Restore and verify the copies

1. Verify the IN-01 and IN-02 sha256 values against those recorded when the backups were taken. A mismatch is stop condition S-01.
2. Record the rehearsal identity: host, `@@hostname`, port, version, `@@global.time_zone`.
3. Create `c1b_before` and `c1b_rehearsal` with the source's default charset and collation (IN-03). Restore IN-01 into each and record each restore's duration.
4. Restore IN-02 and recompute its manifest. It must equal IN-02's manifest.
5. Check that the two restores are identical. Set `REHEARSAL_DB_HOST`, `REHEARSAL_DB_USER=rehearsal_ro`, `EXPECT_SERVER_HOSTNAME` and `MYSQL_PWD` (or `~/.my.cnf`), then run:
   ```
   docs/runbooks/client-1-preservation-check.sh compare c1b_before c1b_rehearsal > B-03-restore-identity.txt
   ```
   Pass: exit 0, every table with equal counts and 0 missing.

## 4. Pre-migration evidence (on `c1b_rehearsal`, read-only)

| Id | Evidence | Command | Pass |
|---|---|---|---|
| B-04 | Diagnostic | `mysql … --table c1b_rehearsal < docs/runbooks/client-1-migration-diagnostic.sql` | The expectations in report §18 step 5. **C1.3 must list a role named `chro`** (otherwise decision D3 is a hard stop, S-06). **C1.4 must be 2** (otherwise S-05). Ignore C1.2's row *estimate* (report §17.10) |
| B-05 | Schema fingerprint | `client-1-preservation-check.sh schema c1b_rehearsal \| sha256sum` | Equals the **81-migration reference** (§9). A difference is S-04: send it to engineering before going on |
| B-06 | Migration fingerprint | `client-1-preservation-check.sh migrations c1b_rehearsal` | `migrations=81`, `names_sha256` equals the reference (§9) |
| B-07 | Row counts, all tables | `client-1-preservation-check.sh counts c1b_before` | Recorded |
| B-08 | Roles, keys, permissions, assignments, logins, reporting lines | Diagnostic C1.3–C1.7 | Recorded. No orphans; reporting-line anomalies 0 |
| B-09 | File references and files present | For each file column: `SELECT COUNT(*) … WHERE <column> IS NOT NULL` (`candidates.resume_path`, `candidate_documents.file_path`, `employees.photo_path`, `offer_letter_templates.file_path`, `ai_documents.file_path`, `imports.file_path`). Check every referenced path against the restored storage | Recorded; the list of referenced-but-missing files kept as the baseline for §6.10 |
| B-10 | Pre-migration audits | Only the diagnostic SQL (B-04) applies. The application's `identity:audit`, `lifecycle:audit` and `ops:verify-integrity` need the current schema and run after the migration (§6) | — |

**Optional reproduction** (only if IN-04 is known):
- Restore IN-01 into a separate database, `c1b_original_check`.
- Run the deployed release's `php artisan ops:migrate` against it.
- Expected: a FAIL at `2026_09_25_135221_grant_phase_four_permissions` with `1054 Unknown column 'tenant_id'`.
- Never run it against `c1b_rehearsal`.

## 5. Migration rehearsal (on `c1b_rehearsal`)

1. Identity check (§2.4).
2. `php artisan migrate:status`. Pending: 98 migrations, from `2026_09_25_135221_…` to `2026_10_05_160000_…`.
3. Run and record:
   ```
   date -u +%FT%TZ; php artisan ops:migrate 2>&1 | tee B-11-ops-migrate.log; echo "exit=${PIPESTATUS[0]}"; date -u +%FT%TZ
   ```
   Record the start, end, duration, exit code, and the count of `DONE` and `FAIL` lines.
4. **Exit code other than 0, or any `FAIL`:** stop (S-07). Keep the log. Run the diagnostic and `migrate:status`, and send them to engineering. Do not re-run, edit or skip anything.
5. `php artisan migrate:status`: 0 pending.
6. `client-1-preservation-check.sh migrations c1b_rehearsal`: `migrations=179`, and `names_sha256` equals the **179-migration reference** (§9).

## 6. Post-migration verification (on `c1b_rehearsal`)

Run in this order and record every output. Write steps are marked ✎: identity check first.

| # | Check | Command | Pass |
|---|---|---|---|
| 6.1 | Data preservation | `client-1-preservation-check.sh compare c1b_before c1b_rehearsal > B-12-preservation.txt` | **Exit 0: no original row lost or altered.** Count changes only in `cache`, `migrations`, `permissions`, `role_has_permissions`, and `roles` (+1 `employee` only if none existed). The only dropped column is `users.employee_id`. Anything else: S-08 |
| 6.2 | Schema | `client-1-preservation-check.sh schema c1b_rehearsal \| sha256sum` | Equals the **179-migration reference** (§9). That is the same as a fresh install of the release |
| 6.3 | Tenancy | `php artisan tenancy:verify` | 0 violations |
| 6.4 | Integrity | `php artisan ops:verify-integrity` | "Integrity OK". The only "look at" items allowed: `identity.usable_tenant_without_active_owner` (until 6.8) and `audit.not_append_only_in_database` (S7-12). The `Database` line's session offset must equal the source's (IN-03 / D4) |
| 6.5 | Identity | `php artisan tenants:run identity:audit --tenant=<slug>` | **`no_effective_chro` or `protected_role_missing` is a HARD STOP (S-06).** Any other ERROR is recorded for decision D2 |
| 6.6 | Access reconciliation | `php artisan tenants:run identity:reconcile-access --tenant=<slug>` (dry run) | The list is recorded and reviewed against D2. ✎ Only if D2 says so: re-run with `--with=execute`, then repeat 6.5 |
| 6.7 | Roles | SQL: id, name, `key`, `is_protected`, permission count for every role | A role keyed `chro` exists, is protected, and holds every permission. `employee` exists exactly once. Custom roles are unchanged (no key, same grants) |
| 6.8 | ✎ Owner | `php artisan tenants:owner <slug> <email from D1>`, then `php artisan tenants:owner <slug>` | The owner is the D1 person, an Active member holding `chro`. 6.4 no longer reports a missing owner |
| 6.9 | ✎ Default pipelines | Counts of requisitions with `pipeline_applied_at` and applications with `pipeline_stage_id`, then `php artisan tenants:run recruitment:assign-default-pipelines --tenant=<slug>`, the counts again, then the command once more | Every requisition without a pipeline, whatever its status, gets the default pipeline. Applications get a stage of their own requisition's pipeline. Stage history is unchanged. The second run assigns 0 |
| 6.10 | ✎ Employee photos and files | `php artisan tenants:run files:privatize-employee-photos --tenant=<slug> --with=dry-run`, then without `--with=dry-run`, then `php artisan storage:audit --list` | No photo on a public disk afterwards. No file reported missing that was present in B-09 |
| 6.11 | Lifecycle | `php artisan tenants:run lifecycle:audit --tenant=<slug>` | 0 errors |
| 6.12 | Final state | `migrate:status` 0 pending; 6.2 and §5.6 references matched | — |
| 6.13 | Smoke test (a person, on the rehearsal URL) | The CHRO (D1 owner) signs in and lands on `/admin/<slug>` with every menu; a recruiter sees their pipeline; the logs show no outbound mail, SMS, WhatsApp, webhook or calendar call | All true |

## 7. Recovery drill

1. Restore IN-01 into `c1b_restore_check`, and IN-02 into a separate path. Record each duration: these are the measured **restore times**.
2. `client-1-preservation-check.sh compare c1b_before c1b_restore_check`: identical. Recompute the storage manifest: identical.
3. Run the diagnostic on `c1b_restore_check`. It must equal B-04 (apart from the database name, the time and the C1.2 estimate). Do this **before any application is pointed at the copy**.
4. Record:
   - **Recovery point:** IN-01's backup time.
   - **Restore time:** the sum of 1.
   - Whether these meet the owner's RPO and RTO (decision D6).
5. Recovery readiness is claimed only if 1–3 passed.

## 8. Stop conditions

Stop, keep every database and log as it is, and report to engineering and the release owner.

| Id | Condition |
|---|---|
| S-01 | A backup checksum does not match, or no matching storage backup exists |
| S-02 | The rehearsal host can reach production, or any outbound call is observed |
| S-03 | The identity check (§2.4) does not match the recorded rehearsal identity |
| S-04 | The pre-migration schema or migration fingerprint differs from the 81-migration reference (§9) without an engineering explanation, including a charset or collation that differs from the source |
| S-05 | Diagnostic C1.4 is not 2, or any other diagnostic expectation differs (report §18 step 5) |
| S-06 | No role named `chro` before the migration, or `no_effective_chro` / `protected_role_missing` after it, or no protected administrative role and owner access at the end. **Hard stop.** Never create or rename a role as a workaround (decision D3) |
| S-07 | `ops:migrate` exits non-zero or reports any `FAIL` |
| S-08 | Data preservation reports a lost or altered original row, an unexpected count change, or an unexpected dropped column |
| S-09 | `tenancy:verify` reports a violation, or `ops:verify-integrity` fails or reports a "look at" item other than the two allowed |
| S-10 | The session time-zone offset differs from the source's (PR-02 / D4) |
| S-11 | A file present before the migration is reported missing after it |
| S-12 | A decision needed for the next step is still open in the decision register |

## 9. Reference values (from Stage A, MySQL 8.4.11)

Produced with `client-1-preservation-check.sh` on the Stage A databases (report §21).

| State | `schema … \| sha256sum` | Shape | `migrations` names_sha256 |
|---|---|---|---|
| 75 migrations (old release) | `f471e77effba4e6595aa606ac4661fac442f3aafc6e3abae9e391d5b25dfbb14` | 69 tables, 657 columns, 275 index rows, 117 FK rows, 0 triggers | `a89641e9ab69ae1eecebd35db716ecec63e709a4d4e1a954fb9e82e0e35b7b7c` |
| **81 migrations (production's failed state)** | `7653d5c629f0d497f966e067dc46c0e84678119fa21ff612253764485b25da0a` | 74 tables, 744 columns, 306 index rows, 131 FK rows, 0 triggers | `3d08037970d790c57d2513293fdd83f0103a3279adb85d1172eaa0808188c162` |
| **179 migrations (after the repair)** | `a1707e7e95f601cee028d51bc5842eb5ed47570b688f8c343a15ad96bda56d07` | 147 tables, 2,044 columns, 1,343 index rows, 592 FK rows, 0 triggers | `798343ed041d659455c78d5d3b098eb9adfe1c911822a7c4fd5171b9fd49d829` |

**Where the 179 reference came from.** Stage A reached it by every route:
- a clean upgrade;
- continuing the failed state;
- restoring a backup of the failed state and continuing it;
- a fresh install of the release.

**The fingerprint is computed from `information_schema`** (columns, indexes, foreign keys, triggers), not from `SHOW CREATE TABLE`, because a dump restore renders some column clauses differently. A different MySQL version may print defaults differently. If IN-03 is not 8.4, engineering re-derives the references on that version before §4.

## 10. Evidence package

| Id | Content | Produced in |
|---|---|---|
| B-01 | IN-01…IN-10 records (no secrets) | §1 |
| B-02 | Isolation proof: network deny, silent `.env` settings (names and values, no secrets) | §2 |
| B-03 | Restore identity and durations | §3 |
| B-04 … B-10 | Pre-migration evidence | §4 |
| B-11 | `ops:migrate` log, times, exit code | §5 |
| B-12 … B-24 | Post-migration results 6.1–6.13 | §6 |
| B-25 | Recovery drill: recovery point, restore times | §7 |
| B-26 | Any stop condition: what, when, outputs | §8 |

## 11. Sign-off

**Rehearsal completed.** This records evidence only. It does **not** approve production.

| Role | Name | Date | Signature | Result |
|---|---|---|---|---|
| DBA / infrastructure (ran it) | | | | NOT RUN |
| Engineering (reviewed B-01…B-26) | | | | NOT RUN |
| Release owner (accepted the evidence) | | | | NOT RUN |

**Production continuation approved.** A separate decision, after the rehearsal is signed. It covers report §18 step 8, the maintenance window, rollback authority and the release identity (D5, D6).

| Role | Name | Date | Signature | Decision |
|---|---|---|---|---|
| Release owner | | | | NOT DECIDED |
| Client #1 business owner | | | | NOT DECIDED |

After sign-off the rehearsal databases and storage copy hold real personal data. They are destroyed on the date the owner sets, and the destruction is recorded (`backup-restore-verification.md` §6).
