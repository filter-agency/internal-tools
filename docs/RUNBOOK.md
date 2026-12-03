# Filter Internal Tools — Runbook

## Environments

| Environment | URL | Branch | Hosting |
|---|---|---|---|
| Production | https://internal.filter.agency | `main` | AWS ECS + RDS, account `425904308311`, `eu-west-2` |
| Staging | https://staging.internal.filter.agency | `staging` | Same account, separate cluster and database |

Production moved from the DigitalOcean droplet (`159.65.19.139`) to AWS on 3 Dec 2026, and the droplet was deleted the same day. A final DigitalOcean snapshot of it is kept in the Filter DigitalOcean account.

DNS for filter.agency is in GoDaddy. `internal` and `staging.internal` are CNAMEs to each environment's load balancer.

### What runs where

Each environment is one ECS cluster on EC2 (Graviton, bridge networking) with three services and a one-off task, all from the same image (`Dockerfile`, `docker/entrypoint.sh`):

| Service | Command | Production count |
|---|---|---|
| `internal-tools-web-<env>` | Nginx + PHP-FPM behind the load balancer | 1 |
| `internal-tools-worker-<env>` | `php artisan queue:work` | 2 |
| `internal-tools-scheduler-<env>` | `php artisan schedule:work` | 1 (never more, or scheduled jobs run twice) |
| one-off task | migrations and any `artisan` command | on demand |

Task counts and memory are set in `deploy/aws/<env>.env` and applied on every deploy. Change them there, not in the ECS console, or the next deploy puts them back. Staging's scheduler is 0 on purpose, so staging never talks to Asana, Breathe or Slack.

The database is MySQL 8.4 on RDS (`internal-tools-rds-<env>`, private). Sessions, cache and the queue are database-backed, as before.

### Configuration and secrets

There is no `.env` file. Each container loads:

- `internal-tools/app/<env>` (Secrets Manager): a JSON object of app settings (APP_KEY, Passport keys, Google, Asana, Breathe, Slack, mail and so on). `docker/entrypoint.sh` turns it into environment variables and rebuilds the config and route caches at start-up.
- `internal-tools/rds/<env>`: database host and credentials.

To change a setting, edit the secret in the Secrets Manager console, then redeploy (re-run the latest "Deploy to AWS" workflow) so running containers pick it up. Never paste secret values into chat or Slack.

APP_KEY must stay the same: stored Google and Asana tokens are encrypted with it, and the Livewire update URL is derived from it.

### Access

Use the CLI profile `internal-tools` (`aws login --profile internal-tools`, then `export AWS_PROFILE=internal-tools`). Logs are in CloudWatch: `/internal-tools/<env>/{web,worker,scheduler,oneoff}`.

---

## Deploy

Pushes to `staging` deploy staging, and pushes to `main` deploy production (`.github/workflows/deploy-aws.yml`). A manual run of the workflow deploys the chosen branch the same way. The workflow (steps in `deploy/aws/release.sh`):

1. Builds the arm64 image and pushes it to ECR, tagged with the commit (skipped if that tag already exists).
2. Checks for pending migrations (`migrate:status --pending=1`, as a one-off task on the new image).
3. **Only if there are pending migrations** (or the check fails): puts the app into maintenance mode, waits for running queue jobs to finish and, in production, takes an RDS snapshot `internal-tools-production-predeploy-<sha>-<run>` (the last 10 are kept).
4. Runs `php artisan migrate --force` (a no-op when nothing is pending).
5. Moves web, worker and scheduler to the new image and applies `deploy/aws/<env>.env`. Web is replaced with no gap; workers finish their current job (up to 2 minutes) before the new ones start.
6. Takes the app out of maintenance mode if step 3 put it in, even if a step above failed.

A deploy without migrations has no downtime. One with migrations is down from step 3 to step 6 (about 9 minutes), because the old code may not work with the new schema.

The whole run takes about 7 minutes without migrations, most of it ECS swapping containers. Deploy logs are in GitHub → Actions. To deploy without a code change, re-run the latest workflow run or push an empty commit.

---

## Rollback

**Bad code, no schema change:** revert the commit on `main` and push, or re-run the "Deploy to AWS" workflow from an earlier successful run. The image for that commit is still in ECR, so it is not rebuilt.

**Bad migration:** `php artisan migrate:rollback` as a one-off task (see below), then deploy the previous commit. Confirm with Paul before running it in production.

---

## Restore from backup

- **Automated RDS backups:** daily at 02:00–02:30 UTC, kept 14 days in production (7 in staging), with point-in-time restore.
- **Pre-deploy snapshots:** one per production deploy, last 10 kept.

Both restore to a **new** RDS instance (RDS console → Snapshots or Automated backups → Restore). Then either point the app at it by updating `internal-tools/rds/<env>` and redeploying, or copy the tables you need across. Put the app into maintenance mode first if you are replacing live data.

Application files are in git and images in ECR. Redeploy the right commit rather than restoring files.

Nightly backups from the droplet era (112 zips, 5 Sep to 3 Dec 2026) are in the S3 bucket `filter-internal-tools-legacy-backups` in the main Filter AWS account (`740197546157`, `eu-west-2`), not the Internal Tools account. They were moved there from DigitalOcean Spaces on 3 Dec 2026.

---

## Running artisan in production

Run a one-off task from the deployed image (it uses the same secrets and database as the app, prints its log and fails on a non-zero exit):

```bash
export AWS_PROFILE=internal-tools
deploy/aws/release.sh run production 900 php artisan <command> [args]
```

For example, `deploy/aws/release.sh run production 300 php artisan breathe:sync-employees --dry-run`. For an interactive shell, use ECS Exec on a running web task (`aws ecs execute-command --cluster internal-tools-production --task <task-id> --container app --interactive --command sh`). ECS Exec ends the command when the session closes, so use a one-off task for anything long-running.

Maintenance mode by hand: `deploy/aws/release.sh down production` and `deploy/aws/release.sh up production`.

---

## Common Artisan commands

In production, run these as one-off tasks (see "Running artisan in production").

```bash
# Run migrations
php artisan migrate

# Import Harvest CSV
php artisan harvest:import /path/to/detailed-time.csv

# Reconcile import against Harvest CSV
php artisan harvest:reconcile /path/to/detailed-time.csv

# Sync start dates, leave dates and employment type from Breathe HR (runs daily at 05:30; see below)
php artisan breathe:sync-employees --dry-run

# Import start dates, leave dates and person type from the HR Employee Matrix (see below)
php artisan users:import-employee-matrix /tmp/employee-matrix.xlsx --dry-run

# Seed the database (local only)
php artisan db:seed

# Clear all caches
php artisan optimize:clear
```

### Import start and leave dates (HR Employee Matrix)

`users:import-employee-matrix` sets each person's start date, leave date and person type (employee or contractor) from HR's "Employee Matrix" spreadsheet. The file holds personal data, so keep it outside the web root and delete it afterwards.

1. Get the HR xlsx into a running web container outside the web root. There is no SSH on AWS: use ECS Exec, or ask Paul.
2. Run it with `--dry-run` and review the output: `php artisan users:import-employee-matrix /tmp/employee-matrix.xlsx --dry-run`. Nothing is written. The table shows `new (was old)` for every field that would change. Read each section underneath: unmatched names, people listed more than once, leave dates before start dates, leave dates that differ from the matrix, skipped rows, and approximated leave dates.
3. Run it for real, without `--dry-run`.
4. Delete the file: `rm /tmp/employee-matrix.xlsx`.

Notes:

- The matrix only marks a leave month, so a leave date is filled in (as the last day of that month) only when the person has none. Saved leave dates are never overwritten. Correct the approximated dates listed in the output in Admin › Users.
- Start date and person type always follow the sheet.
- People are matched on full name, ignoring case. The command refuses a sheet whose month columns don't start at Feb 2024.

### Breathe HR sync (start and leave dates)

`breathe:sync-employees` runs every day at 05:30. It reads every employee from the Breathe HR API and copies **start date, leave date and employment type** onto the matching user. It went live on 24 Oct 2026, and 51 people are linked.

- **Breathe is the source of truth.** Its values, blanks included, replace what is saved here. For anyone linked to Breathe, those three fields are read-only in Admin › Users ("Synced from Breathe HR"). Change them in Breathe and the next sync picks them up.
- **Matching:** by work email, ignoring case. The first match stores `users.breathe_employee_id`, so a later email change doesn't break the link. For someone who left and rejoined, the record with the latest join date wins.
- **Linking by hand:** if Breathe has a different email for someone (for example a personal address), either fix the email in Breathe, or set `breathe_employee_id` on the user to their Breathe ID. Chris Parsons, Gerhard Van Wyk and Mike Williams were linked by hand this way.
- **Person type:** "Employee" or "Contractor" sets the contractor flag. Any other type leaves it unchanged and is reported.
- **No auto-deactivation:** a passed leave date does not deactivate or archive anyone. Do that by hand.
- **Alerts** go to `BREATHE_SYNC_ALERT_EMAIL` when the sync fails, a current Breathe employee has no account here, or a record is bad (leave date before join date, unknown person type). The same set of issues is emailed only once. A clean run resets this.
- **Config** (the `internal-tools/app/<env>` secret): `BREATHE_API_KEY`, `BREATHE_BASE_URL` (production `https://api.breathehr.com/v1`, sandbox `https://api.sandbox.breathehr.info/v1`) and `BREATHE_SYNC_ALERT_EMAIL`. After changing them, redeploy so the containers pick them up.
- **Check by hand:** `deploy/aws/release.sh run production 300 php artisan breathe:sync-employees --dry-run` shows every change and every unmatched person without saving or emailing anything.
- Breathe returns personal data (bank details, NI numbers). Only the fields above are stored, and failed responses are never logged.

The Employee Matrix import below predates the Breathe sync. Don't use it for people linked to Breathe, because the next sync overwrites what it sets.

---

## Contacts

| Role | Person | Contact |
|---|---|---|
| Product owner | Paul Halfpenny | paul@filteragency.com |
| AWS account | Internal Tools account `425904308311` | CLI profile `internal-tools` |
