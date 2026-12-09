# Prepare PostgreSQL and apply the managed account policy

This local operator procedure prepares the account catalog and its audit history. It does not create users,
issue invitations, expose account HTTP or Agent operations, or establish stable User authority.

## Prepare one checkout

Run these commands from the checkout you intend to prepare. For account CLI work, start only the app service
and check that its PostgreSQL driver is available:

```sh
./bin/runtime docker compose up --detach --wait app
./bin/runtime docker compose ps app
./bin/exec php --ri pdo_pgsql
```

If the app image needs to be rebuilt, add `--build` to that `up` command. Install the lockfile explicitly with
`./bin/composer install --no-interaction --prefer-dist --no-progress` if dependencies are not already prepared.
Startup does not install packages, migrate, apply policy, or generate identities or credentials.

For normal web startup, `./bin/up` selects main; `./bin/up --worktree "$PWD"` selects the registered worktree.
If that command reports an HTTPS preview refusal, it does not tell you whether the account CLI is ready.
Use the app commands above and the PostgreSQL checks below to continue CLI setup without changing ingress.
Stop if the app or database is not ready, the driver or dependencies are missing, or migration or policy preview
fails. A healthy app and database do not establish browser readiness.

From that checkout, create the local database password once. The following command refuses to overwrite
an existing file. Keep that file private and keep the password with the matching database volume.

```sh
mkdir -p var
(umask 077; python3 -c 'import secrets; open("var/postgresql.password", "x").write(secrets.token_hex(32) + "\n")')
./bin/runtime docker compose up --detach --wait postgres
./bin/runtime docker compose ps postgres
```

The optional `postgres` service uses PostgreSQL `17.12-bookworm`, the checkout's own private network and
`account_data` volume, and no published host port. Only the app checkout and PostgreSQL's scoped secret mount
receive the password file; Nginx mounts only `public/` read-only. `var/postgresql.password` is ignored and
must contain 64 lowercase hex characters. Yii console connects to `postgres:5432`, database and local DB role
`yii_account`. This is a local administrative connection, not a production credential or least-privilege
production database topology. Compose health checks server readiness; Yii still needs authenticated access
and the current schema. If setup fails, inspect the service and verify the password file matches this volume;
never regenerate it to fix an existing database or import main data into a worktree.

## Migrate, preview, then apply

```sh
./bin/console account:migrate
./bin/console account:policy preview
./bin/console account:policy apply --confirm
```

For a staged install, run `./bin/console account:migrate --to=1` for the catalog, then the default migration
for reference tables, the membership constraint and audit. Version 1 alone is not ready for policy. Migrations
are forward-only and a repeat at the current version makes no schema change.

Run the console only from a trusted operator shell with access to this checkout and its private database.
`--confirm` is required for apply; it is not an identity or permission grant. The audit attributes the action to
the local deployment's system identity, not a named human or a fabricated application User. Preview reads only.
The versioned `config/account-policy.json` is the complete desired managed policy, with stable IDs. Do not
generate IDs at start, edit it for one-off grants, or treat preview as a reservation.

```text
Yii Console -> configured Fight command/query buses -> released AccessControl handlers
                                                       |
                         one PostgreSQL connection <---+-- Common Yii transaction (apply only)
                                                           1. Lock catalog and reference tables
                                                           2. Replan and check current references
                                                           3. Commit catalog changes and restricted audit together
```

Apply replans after acquiring the transaction-duration catalog/reference lock, checks expected state and live
references, and commits changed records and audit together. Custom records are never purged. When nothing
changed, no mutation audit is written. A refused or failed operation does not authorize new work. If the client
did not receive a successful result, do not assume rollback. Restore connectivity and run read-only preview to
compare the current policy with the versioned definition. In an authorized database session, compare the expected
changes with the corresponding restricted audit records in `account_audit`. Do not print those records in shared
logs. A no-change preview alone does not prove what the previous attempt did. If the records are missing,
contradictory, or cannot be tied to the expected changes, stop for operator investigation. Do not retry or backfill
an unacknowledged commit based on the error alone.

User Role, Agent Permission and Feature Permission reference reads use dedicated tables with foreign keys. The
Agent binding is private to the planner and cannot issue, retrieve, rename or manage Agents. A future writer
must use these same authoritative relationships and acquire `AccountSql::fence()` on the same PostgreSQL
transaction **before** reading state it will rely on; it must not write a separate assignment store. The database
lock also conflicts with SQL writes to those tables. Foreign keys reject references to removed records; the
membership constraint rejects protected Permission assignments outside the reserved managed Super Admin Role.

## Restart or stop

Restart only the optional database with `./bin/runtime docker compose up --detach --wait postgres`.
This neither reruns Yii migrations nor reapplies policy. To stop it without discarding data, use
`./bin/runtime docker compose stop postgres`. Main `./bin/down` retains its database volume. The worktree
teardown `./bin/down --worktree "$PWD"` retires **disposable** worktree volumes: do not run it on an
isolated database whose contents must survive. See [local tooling](engineering/LOCAL_TOOLING.md).

## Released package boundary

Yii locks AccessControl `0.11.1` (`2fd910c7d77be645f1f33b45cb2ebc265a89ffa3`) and Common `1.5.3`
(`86f304a674a8f8a1791b4a2ed739eb9733b0b5fc`), the latest stable Common at resolution. The account path uses
Yii DB `2.1.0` and Yii DB PostgreSQL `2.0.1` with `pdo_pgsql`; SQLite `2.0.0` remains only for existing seams.
The released [AccessControl handler and composition guide](https://github.com/johnnickell/fight-access-control/blob/2fd910c7d77be645f1f33b45cb2ebc265a89ffa3/docs/operation-outcomes.md#managed-policy-composition)
include atomic per-change audit in code. The guide still labels that audit section “Unreleased.” Yii configures
it as required for this command; the code and consumer checks are not a package-owner support commitment.
This does not clear [WF-006's stable User-authority hold](../planning/wayfinder/tickets/WF-006-principal-and-authorization-mapping.md).
