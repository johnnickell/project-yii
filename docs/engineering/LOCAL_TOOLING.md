# Local Docker, worktrees and build evidence

Use these commands when preparing, validating or retiring this repository. Install PHP CLI 8.3 or newer with
POSIX support, Git, and Docker with native Compose `!override` support. Planning checks need only PHP and Git
and run offline. Guarded source removal also needs `lsof` and Worktrunk with
`remove --foreground --format=json --yes`. The optional shared HTTPS supplier owns its own prerequisites.

## Planned AccessControl rollout

After Symfony qualification, the [planned AccessControl baseline](../account-setup.md#planned-accesscontrol-baseline)
aligns Docker, `bin/*` and `scripts/*` while keeping Yii's native launcher. The host-wide OpenAPI and named-form
validation exports are future work; today's private account-only OpenAPI artifact is not a served document. The
rollout also targets separate development and production PHP profiles (production for staging), a scheduler with
overlap protection, scalable async Command and Event workers, and authorized post-commit Mercure notifications.
Use the current tooling below until Yii's rollout is verified.

## Select the checkout

Resolve main from the first Git worktree registration and verify its Git common directory, even from a linked
subdirectory. Work and Build reuse the selected registration. Sync reuses its bound registration or uses the
current allocation rule for an authorized recreation; Land retires only the exact bound checkout and runtime.
Keep run IDs, revisions, locks, handoffs and reports in canonical `.runs/`, not on a disposable checkout or in a PR.

Both source layouts are supported:

| Exact registered source | Generated runtime state |
| --- | --- |
| Existing paths, including `<main>/.runs/worktrees/<slug>` | `<main>/var/worktrees/<project>`; any existing `.runs/compose/<project>` stays in place |
| `<main-parent>/.worktrees/<main-basename>/source/<slug>` | `<main-parent>/.worktrees/<main-basename>/runtime/<project>` |

`./bin/runtime inspect --worktree /exact/path` reports the current Git revision, project, runtime and locator
without writing config. It also reads the surviving locator after source removal. There is no migration: aliases,
foreign workspace slots, conflicting state or a replaced external runtime directory stop the operation.

The allocation default remains unchanged until the installed Agent OS workflow and supplier, and rollout with
Slim, are qualified. To exercise workflows on an existing external fixture, register its exact vacant path using
the normal approved Git or Worktrunk procedure and pass it explicitly. To qualify the **default**, QA follows
[TASK-00043](https://github.com/johnnickell/project-yii/blob/b3294a2a2c1d4650218c09f6efbc81a61d2df429/planning/tasks/00043-TASK.md) in a disposable canonical project without supplying a checkout.
Explicit registration or selection does not prove default allocation. When that rollout is approved, the installed
provider reads `.config/fight-worktree-layout` in canonical main (`sibling-v1` plus a newline) for **new**
allocations. Removing the declaration rolls back allocation only; never move an existing checkout or locator.

Bare `bin/up` starts the primary stack only when run from the primary checkout. From a linked checkout,
`bin/up` requires `--worktree` with the exact absolute registered path, even for `--build-only`. A branch,
short name, or alias is not a startup selector. Bare `bin/down` still selects primary, so always use the exact
`--worktree` path to stop a linked stack. Tooling, Composer and focused wrappers inside a linked checkout
select its project automatically. Do not set `COMPOSE_FILE` or `COMPOSE_PROJECT_NAME` to choose a target.

```sh
./bin/up                                      # Main stack
./bin/down                                    # Main down, named data volumes retained
./bin/up --worktree /absolute/registered/path  # One isolated stack
./bin/down --worktree /absolute/registered/path
```

Other runtime tools can resolve branches and unambiguous short names. Ambiguity fails before effects. Each
worktree's project hashes the canonical repository and exact checkout path, not the branch. After a branch
change, the runtime owner must reconcile the existing locator before startup or any Compose wrapper command,
including `ps`. An external runtime directory, Docker resource or reserved image tag without the exact locator
also blocks preparation; recover the original proof, not a replacement. A nonempty checkout-local `var/runtime`
also blocks sibling preparation because the external mount would hide it. An existing external `app-runtime/`
must be a real directory private to the invoking user. Startup checks these conditions before asking the HTTPS
supplier to ensure a binding, and Compose checks again before writing config. Worktree ports
bind dynamically on loopback; inspect the actual published port
with `./bin/runtime docker compose ps`. Compose health is not proof of an application/browser journey. No shared
ingress enrollment, custom DNS, certificate enrollment, database migrations or imported main data is implicit.
Already-enrolled local projects maintain their host binding and HTTPS preview during startup as described below.

From the selected isolated checkout prepare dependencies/runtime with:

```sh
./bin/up --worktree "$PWD"
./bin/composer install --no-interaction --prefer-dist --no-progress
./bin/build
./bin/build --force                           # Deliberate fresh application gate
./bin/exec php --version
./bin/exec php-fpm --version
./bin/runtime inspect
```

`bin/up --worktree PATH --build-only` builds images without starting the stack. This repository's tooling
service is `app`. Composer/quality commands retain the local project's dependency and coverage policy.
The app image maps its `systemuser` account to the invoking host UID/GID through local build arguments.
Preparation does not recursively change checkout ownership. Generated config stays private to its host owner,
and application dependencies and caches use the mapped account. External checkouts mount only their source and
an exact `app-runtime/` directory from their private runtime, not the shared `.worktrees/` parent or main.
The native Git common directory is mounted read-only so linked Git works without a metadata copy. Main and
legacy checkouts keep their current data locations.

## Two caches with different lifetimes

Docker's ordinary shared builder retains downloaded layers and build cache across worktrees. Lifecycle down
never runs a machine-wide prune, clears a shared builder or force-removes an immutable image ID. Isolated down
removes only reserved task image tags, project containers, private networks and disposable named volumes.
Main down preserves named data volumes. Unknown resource labels and foreign consumers, including stopped
containers, hold the affected teardown instead of being treated as disposable.

A normal `bin/build` runs offline planning validation and checks the running app's CLI PHP version before
considering reuse. If the app is absent or still runs an older patch, rebuild and recreate it with the same
startup command above. The lock and non-reused gate attempts live at `<main>/.runs/build/gates/<checkout-key>/`,
where the key is the SHA-256 of the exact registered source path. This is independent of the TASK coordinator
lock and of Compose. The checkout-local `var/build.json` points to the original successful receipt and log
under `runs/<gate-id>/` in that gate workspace. Reuse requires identical source, installed dependencies/lockfile,
governing instructions and generated artifacts, plus unchanged original evidence. Apart from the PHP version preflight, reuse does not query the runtime or fingerprint
container identity, database contents/schema/identity, other runtime tools or inherited environment values.
Ordinary planning record Markdown is excluded from application inputs; planning conventions, agent instructions,
ADRs, templates and executable planning inputs remain covered. Symlink targets and bytes/modes are covered.
Missing, changed or unreadable evidence cannot qualify a hit. Concurrent builds refuse the same checkout's lock; different checkouts do
not share gate state. Leave the lock file in place after the process releases it. The receipt records the
producer checkout and its starting Git revision; it describes the tested files, not necessarily a clean commit.

A cache hit skips build preparation, including dependency installation/update and image builds.
On a miss, configured preparation runs first and its resulting dependency contents become the gate inputs.
A miss executes the entire existing gate and reports its reason and original exit. `--force` invalidates the
pointer before fresh execution; failures never publish a success. Changing Pi roles or recreating runtime
services does not invalidate an otherwise qualifying receipt when the app passes the PHP preflight.
Old cache formats require one fresh gate; old logs and receipts stay where their original links point.
An existing checkout-local `var/build.lock` is checked in place so an already-running old gate is not displaced.
Update from an idle checkout and do not
start old and new gate writers against the same source. After an interruption, confirm the original gate and
its children stopped before starting a new attempt; never delete a lock or treat a partial receipt as a pass.
Report fresh planning separately from the named original application receipt; a cache hit does not provide
independent Review/QA acceptance or permit publication/merge by itself.

The selected runtime directory contains generated Compose configuration and its locator, not a second resource
inventory or a worker/PID admission ledger. Application boot never depends on `.runs/`.
Keep evidence while consumed; record final results in the existing work record/PR before retiring exact owned
scratch and generated output. Preserve unknown/unique data and unrelated sessions. No new TASK record is
required for this explicitly authorized rollout.

## Record a detached build

Resolve the canonical base and use the TASK run already selected by Work, Build, Sync or Land. From the
registered checkout, set `task_run` to that run's exact absolute path under the canonical
`.runs/tasks/TASK-NNNNN/runs/<run-id>/`. If the private capture directory cannot be reserved, stop before
launching screen and check that the selected TASK run exists and is writable.

```sh
(
  umask 077 || exit 1
  capture=$(mktemp -d "${task_run:?Set task_run to the selected TASK run}/gate-screen.XXXXXXXX") || {
    printf '%s\n' "Cannot reserve a build capture in $task_run" >&2
    exit 1
  }
  printf 'Build capture: %s\n' "$capture"
  screen -dmS "yii-${capture##*.}" /bin/zsh -lc '
    umask 077
    ./bin/build > "$1/build.log" 2>&1
    print -r -- $? > "$1/build.exit"
  ' zsh "$capture"
)
```

Save the capture path with the handoff. Inspect both files; only exit `0` with a matching inspected log
is a pass. When reconnecting, inspect the same capture and the original process before retrying. A retry
gets its own capture within the same TASK run. Neither screen nor the gate should create a loose log.

## Inventory old evidence without moving it

Start read-only: list only top-level `.runs/` entry types and trace known writer, reader, and historical
references. Note Git registrations and exact, parent or child overlap with host readers and Docker binds,
including stopped containers. A missing handle or unavailable inventory does not prove inactivity. Classify
as **keep**, **relocate**, **retire** or **unresolved**, recording the owner and reason. Protect live or shared
paths, unknown owners, private data, locks, reports, recovery locators and required history. Names and dates
do not grant permission. Never move source registrations or runtime to tidy evidence.

For an explicitly selected inactive disposable batch, save an exact old-to-new path map, modes, SHA-256 file
hashes, empty directories and exclusions outside both ends. Confirm exclusive ownership and recheck readers,
mounts, permissions, manifests and vacant destinations immediately before each same-filesystem move. Stop on
changed bytes, aliases, ambiguity or collisions. After interruption, compare both endpoints to the recorded
manifest: only matching source means pending; only matching destination means already moved. Otherwise stop.
Verify old references through the checked map (no compatibility symlinks), and apply the same checks in
reverse to rehearse restoration. Repeat the forward preview at the completed state: no new moves should be
proposed. This procedure does not authorize a real historical move, retirement or upload.

## Retire Docker before source

Both guarded finish commands below retire Docker through public `bin/down --worktree PATH` before retiring
source. For a sibling worktree, down requires its exact locator before acting on remaining runtime state,
Docker resources or reserved image tags. A Git registration alone is not enough. If all are absent, down is a
no-op. Otherwise, recover the original locator with the runtime owner; do not generate a replacement from the
path. Down passes its teardown model directly to Compose without writing runtime state. Repeating a finish
uses native Docker inventories; unavailable inventory is an error. Keep the locator until source retirement.
Do not delete source with raw Git/rm, force Worktrunk or bypass its hooks.

After required independent acceptance, exact publication verification and durable outcome recording, run from
the canonical safe checkout:

```sh
./bin/runtime finish --worktree /absolute/registered/path   --outcome /absolute/surviving/outcome.md --published-oid FULL_OID   --pr https://github.com/OWNER/REPOSITORY/pull/NUMBER
```

Keep the outcome outside both disposable source and generated runtime. Delivery finish checks the exact local
revision, live PR and published head, and the surviving outcome before it invokes down. It rechecks proof before
removing source, the eligible local ref or remaining configuration. Use public `bin/down --worktree PATH` for
separately authorized runtime-only cleanup; it does not require publication proof. The original supplier owns
retirement of an enrolled binding. Follow [binding recovery](#recover-an-enrolled-binding-retirement) while the
checkout is still registered. Both `finish` and `finish-qa` retain enrolled source and saved settings until Yii
can revalidate retirement with the original supplier. For an external checkout, both finish commands also hold
on any nonempty or aliased checkout-local `var/runtime`,
even if the sibling runtime has no saved origin and the Git marker is absent. Keep both locations and ask the
runtime owner to reconcile the conflict. The guarded remover rechecks the pinned sibling runtime directory
identity before teardown, Git removal and configuration removal. It also requires clean source,
qualified runtime state and no remaining consumers or filesystem protections. It inspects mount inventories
before probing overlapping parent mounts; unrelated mounts do not need process inspection. Stopped direct bind
consumers, known readers and unknown visibility hold removal. Host readers and overlapping mounts are rechecked.
All ignored files inside the delivered task checkout are disposable, including dependency installs and
build output. Save anything needed for delivery in the PR or surviving outcome before running finish. It rechecks effective
pre/post-remove hooks in both canonical and target contexts. Only absent hooks or the exact repository hook
in `.config/wt.toml` are admitted; unknown/user/changed hooks retain source without suppressing Docker down.
Native per-invocation consent never persists trust or skips a hook. A canonical checkout missing the supported
`bin/down` must adopt it through normal delivery before removal; do not patch an active main checkout to
circumvent that hold.

An open PR qualifies once it is ready for review and its exact head is published. Check status
does not affect cleanup. A verified merged PR also qualifies.
Finish uses Worktrunk's ordinary clean-source and branch checks without force. An exact unmerged local ref may be
retained; the remote PR branch survives. Verify source, registration, local ref outcome, runtime and generated
config separately. An unqualified legacy `.runs/compose/<project>` directory stays for its owner to reconcile.
After successful retirement, repeat using the original absolute path; do not redirect through a surviving ref.

## Runtime-free qualification fixtures

An owning qualification caller can load `scripts/Tooling/bootstrap.php` and call
`YiiTooling\WorktreeRemoval::remove($primary, $exactCheckout, $expectedOid, runtimeFreeFixture: true)`. This is for generated local Git fixtures. The caller must establish ownership.
The guard requires absent remotes, application declarations, runtime settings and project Docker resources,
successful native inventories and absent effective removal hooks. The existing source, ancestry, consumer
and protection checks still apply. Retry only with the original absolute path. Published delivery and
application QA environments use their separate Docker-first finish commands.

## Exact-revision QA fixtures

The [QA agent](../../planning/agents/shared-workflows.md#qa-ownership) uses this lifecycle for an approved,
disposable Yii application fixture, not a delivery checkout. Keep proof and logs in the canonical QA evidence
directory, outside the fixture. Use a surviving canonical checkout with `finish-qa` and both layout readers before retiring an external fixture;
the tested revision itself need not contain `finish-qa`. An older baseline without the external runtime reader
must be prepared at a legacy path.

Set `task=task-NNNNN` (lowercase) and `oid` to the approved **full** commit OID. Use different OIDs for the
candidate and the comparison baseline. Check `git worktree list --porcelain`, the exact ref and path, and
`git config --get-all core.hooksPath` plus the effective Git `post-checkout` hook before allocation. Only use
qualified checkout hooks and trusted revisions; compare the target wrappers, Compose, Docker/startup files and
project Worktrunk hooks with qualified inputs before running them. Do not bypass hooks or change global trust.

```sh
root=$(git rev-parse --show-toplevel) # Run from canonical main, not a linked worktree
ref="qa/$task/$oid"
fixture="$root/.runs/worktrees/qa-$task-$oid" # Legacy path; verify it is ignored
# Alternatively, for a revision that supports sibling runtime:
# fixture="$(dirname "$root")/.worktrees/$(basename "$root")/source/qa-$task-$oid"
test "$(git rev-parse --verify "$oid^{commit}")" = "$oid" &&
  git worktree add -b "$ref" "$fixture" "$oid"
git -C "$fixture" status --short --branch
git -C "$fixture" rev-parse HEAD
```

The path and its parents must not be aliases. Use a new path/ref pair with no leftover runtime or locator.
If ordinary finish retained exactly this unmerged ref and reported source/runtime/config absent, verify the
ref still points to `"$oid"` and is not registered elsewhere, then reopen at the same path with
`git worktree add "$fixture" "$ref"`. Do not switch, reset or force an existing registration. Stop on a failed
allocation or changed identity before preparing the runtime.

For loopback-only preparation, run `./bin/runtime docker compose up --detach --build --wait app web` **from the
fixture**, not main. Prepare its locked dependencies and client assets as in [account setup](../account-setup.md).
Use only fixture-local synthetic settings and the private Compose PostgreSQL and Mailpit services when needed.
Do not import main data or point the fixture at shared stores. Loopback HTTP is not account or browser QA over
HTTPS. Do not provision an enrolled preview for this full fixture lifecycle until the original supplier can
supply exact retirement proof that Yii can revalidate. Record the hold; do not test against main or use
forwarding headers as a substitute. No implicit trust, DNS, privilege or shared-service changes.

After testing, save evidence outside the fixture, leave its directory, and stop its consumers. If an enrolled
fixture already exists, scoped runtime-only `./bin/down --worktree "$fixture"` remains available. Verify its
route is down and coordinate binding retirement with the original supplier while the checkout is registered.
Unload only the owned host block before removing any referenced leaf; otherwise retain the leaf and record
the hold. Yii does not change shared ingress configuration or certificates. Keep source and enrollment evidence
while guarded finish is blocked. For a standalone fixture, run from the canonical root:

```sh
./bin/runtime finish-qa --worktree "$fixture" --oid "$oid"
```

This is discard consent for the selected fixture's Docker data, `vendor/`, `client/node_modules/`, `public/dist/`,
`var/cache/`, `config/.merge-plan.php`, `.phpunit.result.cache`, and its synthetic `var/account.env`,
`var/postgresql.password`, `var/invitation.key`, and `var/password-reset.key`. A checkout-local
`var/runtime/enrolled-preview.json` is disposable only for a legacy-layout standalone fixture with no
enrollment evidence. For an external checkout, that local file is competing state even if it contains `null`.
The regular, nonaliased `.composer/.htaccess` file is also disposable if it contains exactly Composer's `Deny from all`
marker (no newline). Other `.composer/` files, aliases and altered marker bytes retain source.
Keep evidence and unique data out of those paths. Do not start or reconfigure the same fixture during retirement.
With no exact runtime locator, `finish-qa` only proceeds if scoped Docker resources, generated config and
saved enrolled-preview output are absent. A matching path, Docker label or Git ref alone doesn't qualify leftover runtime. If the locator is missing and
anything remains, stop and recover the original proof with the fixture owner. Do not generate a replacement
locator from the path or use `down` to bypass the hold.

With a qualifying locator, Docker retirement can succeed while source is retained for unknown output, dirty
source, consumers, protections or unqualified hooks. A legacy `down.json` is removable only if it matches the
exact generated model and passes the configuration protection checks. Finish removes only the entries it
qualified. Unexpected or replaced output is held for the owner, with the locator available for retry. Finish
removes the locator only once the directory is otherwise empty. If an interruption during final removal leaves
an unlocated state directory, the fixture owner must reconcile it. Check source, registration, runtime and config absence separately.
An exact unmerged ref may be retained by Worktrunk; do not force-delete it. Retry only with the original path and
OID. This does not replace `finish` or its live publication proof.

## Local QA and shared HTTPS

For an unbound linked checkout, verify that the original supplier has no binding for its Git admin directory and
that the checkout has no saved HTTPS origin or Fight checkout marker. This can be a linked checkout of an
already-enrolled project: use the [loopback preparation above](#exact-revision-qa-fixtures) rather than
`bin/up`, which would enroll it. Keep other enrollment writers idle for this checkout during preview and leaf
operations. Prepare its dependencies and start its own app and web containers first.

From that checkout, set `supplier` to the exact canonical checkout of the existing Fight Agent OS supplier.
Omit `--supplier` only if you have verified [discovery](#automatic-local-domain-registration) selects it. The
supplier requires an OpenSSL with `x509 -checkhost` and `verify -verify_hostname`. On macOS, select an already
installed compatible binary with `FIGHT_INGRESS_OPENSSL=/absolute/path/to/openssl` if needed, including for
preview and certificate status. Never install trust or start shared services from this procedure.

```sh
./bin/ingress certificate --certificate-action setup --supplier "$supplier" --worktree "$PWD"
# Herd only: prepare the exact scoped include before preview (see below).
./bin/ingress preview --supplier "$supplier" --worktree "$PWD"
./bin/ingress certificate --certificate-action status --supplier "$supplier" --worktree "$PWD"
```

Setup prepares the exact `<compose-project>.localhost` leaf with the existing CA. It does not verify a route.
In external mode the existing router must pass the exact TLS name to Fight; in Herd mode, prepare the exact
name in the owned include before preview. For one framework, `./bin/ingress herd-config --supplier "$supplier"`
renders a candidate only. For multiple frameworks, use the supplier's documented combined command. Follow
`docs/engineering/LOCAL_INGRESS.md#scoped-task-preparation-and-retirement` in the supplier checkout: preserve
peer blocks and all referenced leaves, qualify the full test and graceful reload of the same master, and stop
if the exact operation lacks privileges. Do not start or restart shared services to fix a task-local route.

`bin/ingress status` in the supplier checks *all* rendered names; a peer failure there neither proves this preview
is down nor qualifies it. Yii prints the selected ready URL only after the supplier reports that exact URL and a
separate request through the normal HTTPS front door returns 200 at `/`. The request uses verified TLS without
following redirects or reading `.curlrc`. The scoped certificate status is useful to diagnose that one name.
This is a root smoke check, not browser trust or an account journey.

Stop this checkout and its gateway with `./bin/down --worktree "$PWD"`. Check that its route no longer serves
and that peer routes still work. Unload any owned Herd block before leaf removal and never remove a leaf that a
loaded or pending include still references. While the checkout is still registered and remains unbound, use
`./bin/ingress certificate --certificate-action remove --supplier "$supplier" --worktree "$PWD"` to remove only
that standalone leaf. Keep shared project wildcard leaves, the CA, trust and peer routes.

## Maintainer ownership

`etc/local-tooling.json` binds local runtime setup, the gate and artifact paths. Update it whenever those contracts
change. The PHP entry points in `scripts/` use the standalone `scripts/Tooling/` helpers. TASK-00036 used Fight
Agent OS `090ac321a438ef77fda1ed5580a36aabafe24824` for native command, planning and cache patterns and for
macOS source protection. The guard qualifies ownership and mount boundaries before descent, checks flags and ACLs
in bounded batches, and checks ambiguous entries individually without stripping protections. Yii owns the policy
and does not load tooling from a sibling repository. Validate changes through the existing wrappers and native
Compose/Worktrunk, outside product test suites.

Local development builds set native `BUILDX_NO_DEFAULT_ATTESTATIONS=1` for the build command so cached executable layers retain a stable immutable image identity instead of a timestamped attestation index. Release/publication commands retain their own policy. This does not permit publishing local images.

Use `./bin/runtime docker ps` to list all selected-checkout containers and their published ports, including plain-run tool previews. `docker compose ps` lists Compose services only.

## Automatic local domain registration

The reviewed local Fight installation owns its canonical `var/local-ingress/hosts.json`.
Configure discovery once with that supplier's `bin/local-domain install`, or set
`FIGHT_INGRESS_SUPPLIER` to its absolute checkout path for one invocation. Discovery
uses `fight/local-ingress.json` beneath `XDG_CONFIG_HOME` (default `~/.config`), never
a private author path. DockerProxy is optional; the standard supplier supports its
own loopback front door and scoped DNS. Unenrolled projects retain ordinary startup.

Enroll this app's chosen `local.{domain}` explicitly using the supplier's
`bin/local-domain plan --project-root /absolute/canonical/app --namespace local.example.com
--primary`, then apply the printed plan. `local.example.com` is illustrative; this
starter does not choose a public domain for its users. DNS, trust and project leaf preparation remain separate, explicitly authorized operations. QA may use an
already authorized scoped setup; a missing permission or shared setup is a prerequisite, not a request for the
operator to run the test.

Once enrolled, `bin/up --worktree /exact/path --task TASK-NNNNN` updates the shared
local registry, including build-only preparation. Existing bindings remain stable;
new worktrees may infer a TASK only from `feature/task-NNNNN-*` and its actual record.
An explicit TASK that conflicts with the selected TASK branch or existing binding is refused. Startup passes
Fight the exact `id:host` from `local-domain ensure` using `bin/ingress preview --expect-binding`. It never
retries without that expectation. Main uses its explicitly assigned base name. If discovery is missing for a
checkout with a saved HTTPS origin or Fight checkout marker, startup stops before Compose. Restore discovery
or set `FIGHT_INGRESS_SUPPLIER`. If a configured supplier returns no binding but the checkout has either a saved
origin or a Fight checkout marker, startup and standalone preview stop rather than falling back. Verify the
intended supplier with its `bin/local-domain status` and reconcile the checkout's enrollment before retrying.
Fight can retain the Git marker after explicit retirement, and status does not distinguish a retired binding
from a missing row in the wrong registry. Yii therefore does not start an unbound preview from that ambiguous
checkout or discard either piece of evidence. Follow Fight's scoped retirement procedure; do not erase the
marker or saved origin to make startup proceed. A changed binding, invalid certificate, or broken route prevents
HTTPS readiness. Startup does not enroll trust, restart shared services, or import data.

The [enrolled HTTPS flow](enrolled-https-flow.md) shows the request path: browser → shared Fight ingress →
checkout TLS gateway → owned Unix socket → private relay → Yii Nginx → PHP. The gateway checks the TLS server
name and exact Host. Yii qualifies the native gateway and relay after Fight verifies normal HTTPS reachability.
It records the bound host, relay address and Docker ID alias in `var/runtime/enrolled-preview.json` inside the app.
On the host this file is in the external runtime's `app-runtime/` directory for sibling checkouts; main and
legacy checkouts still read it from their own `var/runtime/`. Rerun `bin/up` or `bin/ingress preview` after
recreating the relay.

PHP accepts the enrolled HTTPS scheme only when Nginx's native TCP peer matches the recorded address, that
alias still resolves to exactly the same address, and the Host exactly matches the binding. Forwarding headers
do not affect this decision, including on the published HTTP port. Yii's request and native absolute URL
generator use that scheme and authority. Native TLS remains valid; plain HTTP and unenrolled URLs are unchanged.
The local Docker operator and the selected checkout's private bridge members are trusted, as in Fight's
`docs/engineering/ingress-preview/README.md`. This is not production proxy configuration.

`bin/ingress` can use the same discovery pointer when `--supplier` is omitted. Standalone `preview` reads
`bin/local-domain status` instead of registering a name. It pins an existing binding, or delegates the
supplier's legacy `<project>.localhost` preview for a linked checkout with no binding, saved origin, or Fight
checkout marker. Before delegating either kind of preview for a sibling checkout, Yii refuses a nonempty
checkout-local `var/runtime`, including a saved origin the external mount would hide. Reconcile the state
with its owner rather than deleting evidence. The supplier cannot pin the absence of a binding, so finish any
enrollment changes before running standalone preview. Yii does not report an unexpected ready URL or replace
its saved origin.
`bin/down` stops runtime but retains names for restart. Project leaves cover the base and one-level wildcard;
use explicit certificate `renew`/`restore` and refresh affected gateways, preserving the shared CA.

### Recover an enrolled binding retirement

Keep the original supplier, canonical app root, exact registered path and binding ID/host identified. Retire
Docker first with Yii's `bin/down --worktree "$checkout"` and verify the selected gateway and route are gone.
The supplier owner can explicitly retire just that binding via its supported commands:

```sh
"$supplier/bin/local-domain" plan --remove --project-root "$root" --worktree "$checkout"
# Inspect checkout, previous host, inbox and tool names, and the null next host.
"$supplier/bin/local-domain" apply "$reviewed_plan"
"$supplier/bin/local-domain" status
```

Keep the checkout registered. If interrupted, inspect status from the same original supplier before retrying;
if the exact binding is still present, use a fresh reviewed plan. An inventory error is not absence. The supplier
validates the registry contents, checkout and plan under its lock at apply, but consumes a successful plan and
returns no durable, binding-specific retirement result. Status returns a snapshot, with no stable registry
identity or retirement history; even a missing registry can report an empty inventory. Yii cannot revalidate
that proof after interruption. Do not substitute the current discovery pointer, edit the registry, or clear the
Git marker or saved HTTPS origin. The supplier's removal-only support for certain legacy consumer locators does
not qualify them for Yii Docker or source removal. Keep source, locator and saved settings until the original
supplier provides revalidatable proof. Do not create a disposable enrolled checkout until its complete retirement
can be qualified. No part of this hold prevents already-authorized runtime-only teardown with a Yii locator.

This adapter rollout was authorized with Fight Agent OS TASK-00589 on 2026-11-10.
Only local tooling changes; no framework product capability or dependency upgrade.
Validate with native commands and this repository's full gate. Independent acceptance,
publication and live installation remain separate from implementation.
