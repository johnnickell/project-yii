# Prepare PostgreSQL and apply the managed account policy

This local operator procedure prepares the account catalog and its audit history. It does not create users,
issue invitations, expose account HTTP or Agent operations, or establish stable User authority.

## Prepare one checkout

Start the app with the normal `./bin/up` for main, or `./bin/up --worktree "$PWD"` from the registered worktree.
Install the lockfile explicitly with `./bin/composer install --no-interaction --prefer-dist --no-progress`.
Container startup does not install packages, migrate, create policy or generate identities or credentials.

From that checkout, create the local database password once. The following command refuses to overwrite
an existing file. Keep that file private and keep the password with the matching database volume.

```sh
mkdir -p var
(umask 077; python3 -c 'import secrets; open("var/postgresql.password", "x").write(secrets.token_hex(32) + "\n")')
./bin/runtime docker compose up --detach --wait postgres
./bin/runtime docker compose ps postgres
```

The optional `postgres` service uses PostgreSQL `17.12-bookworm`, the checkout's own private network and
`account_data` volume, and no published host port. `var/postgresql.password` is ignored and must contain
64 lowercase hex characters. Yii console connects to `postgres:5432`, database and local DB role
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
                         one PostgreSQL connection <---+-- catalog, references and restricted audit
                                                       +-- Common Yii transaction (apply only)
```

Apply replans after acquiring the transaction-duration catalog/reference lock, checks expected state and live
references, and commits changed records and audit together. Custom records are never purged. When nothing
changed, no mutation audit is written. A refused or failed operation does not authorize new work. If the outcome
is uncertain, restore connectivity, preview current state and inspect restricted evidence through an authorized
database session before deciding whether to apply again. Do not blindly retry an unacknowledged commit.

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
