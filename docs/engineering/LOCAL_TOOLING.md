# Local Docker, worktrees and build evidence

Use these commands when preparing, validating or retiring this repository. Install PHP CLI 8.3 or newer with
POSIX support, Git, and Docker with native Compose `!override` support. Planning checks need only PHP and Git
and run offline. Guarded source removal also needs `lsof` and Worktrunk with
`remove --foreground --format=json --yes`. The optional shared HTTPS supplier owns its own prerequisites.

## Select the checkout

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
worktree's project hashes the canonical repository and exact checkout path, so branches may change without
renaming its resources. Worktree ports bind dynamically on loopback; inspect the actual published port with
`./bin/runtime docker compose ps`. Compose health is not proof of an application/browser journey. No shared
ingress enrollment, custom DNS, certificate enrollment, database migrations or imported main data is implicit.
Already-enrolled local projects maintain their host binding and HTTPS preview during startup as described below.

From the selected isolated checkout prepare dependencies/runtime with:

```sh
./bin/up --worktree "$PWD"
./bin/composer install --no-interaction --prefer-dist --no-progress
./bin/build
./bin/build --force                           # Deliberate fresh application gate
./bin/exec php --version
./bin/runtime inspect
```

`bin/up --worktree PATH --build-only` builds images without starting the stack. This repository's tooling
service is `app`. Composer/quality commands retain the local project's dependency and coverage policy.
The app image maps its `systemuser` account to the invoking host UID/GID through local build arguments.
Preparation does not recursively change checkout ownership: canonical `var/worktrees/` configuration stays
private to its host owner, and application dependency/cache files use that same identity.
Main and worktrees have separate images, networks, source mounts and generated output. The native Git common
directory is mounted read-only so linked-worktree locators function without a metadata copy.

## Two caches with different lifetimes

Docker's ordinary shared builder retains downloaded layers and build cache across worktrees. Lifecycle down
never runs a machine-wide prune, clears a shared builder or force-removes an immutable image ID. Isolated down
removes only reserved task image tags, project containers, private networks and disposable named volumes.
Main down preserves named data volumes. Unknown resource labels and foreign consumers, including stopped
containers, hold the affected teardown instead of being treated as disposable.

A normal `bin/build` first runs offline planning validation freshly. The checkout-local `var/build.json` points
to the original successful full-gate receipt and log under ignored `.runs/build/`. Reuse requires identical
source, installed dependencies/lockfile, governing instructions and generated artifacts, plus unchanged
original evidence. Database contents/schema/identity, containers, runtime tools and inherited environment
values are not fingerprinted or queried for cache reuse. Ordinary planning record Markdown is
excluded from application inputs; planning conventions, agent instructions, ADRs, templates and executable
planning inputs remain covered. Symlink targets and bytes/modes are covered. Missing, changed or unreadable
evidence cannot qualify a hit. Concurrent builds refuse the same checkout's lock.

A cache hit skips build preparation, including dependency installation/update and image builds.
On a miss, configured preparation runs first and its resulting dependency contents become the gate inputs.
A miss executes the entire existing gate and reports its reason and original exit. `--force` invalidates the
pointer before fresh execution; failures never publish a success. Changing Pi roles or recreating runtime
services does not invalidate an otherwise qualifying receipt. Old cache formats require one fresh build.
Report fresh planning separately from the named original application receipt; a cache hit does not provide
independent Review/QA acceptance or permit publication/merge by itself.

Ignored `var/worktrees/<project>/` in canonical main contains generated Compose configuration and a locator,
not a second resource inventory or a worker/PID admission ledger. Application boot never depends on `.runs/`.
Keep evidence while consumed; record final results in the existing work record/PR before retiring exact owned
scratch and generated output. Preserve unknown/unique data and unrelated sessions. No new TASK record is
required for this explicitly authorized rollout.

## Retire Docker before source

The single `bin/runtime finish` command below runs public `bin/down --worktree PATH` first. Repeating it uses
native Docker inventories; unavailable inventory is an error. Preserve the locator until source retirement.
Do not delete source with raw Git/rm, force Worktrunk or bypass its hooks.

After required independent acceptance, exact publication verification and durable outcome recording, run from
the canonical safe checkout:

```sh
./bin/runtime finish --worktree /absolute/registered/path   --outcome /absolute/surviving/outcome.md --published-oid FULL_OID   --pr https://github.com/OWNER/REPOSITORY/pull/NUMBER
```

The outcome must survive outside disposable source. Finish invokes down first and checks the exact live PR,
ref and published OID. The shared guarded remover then requires clean tracked/untracked source, no active source consumers and no filesystem protections.
All ignored files inside the delivered task checkout are disposable, including dependency installs and
build output. Save anything needed for delivery in the PR or surviving outcome before running finish. It rechecks effective
pre/post-remove hooks in both canonical and target contexts. Only absent hooks or the exact repository hook
in `.config/wt.toml` are admitted; unknown/user/changed hooks retain source without suppressing Docker down.
Native per-invocation consent never persists trust or skips a hook. A canonical checkout missing the supported
`bin/down` must adopt it through normal delivery before removal; do not patch an active main checkout to
circumvent that hold.

An open PR qualifies once it is ready for review and its exact head is published. Check status
does not affect cleanup. A verified merged PR also qualifies.
Finish removes the checkout with Worktrunk's ordinary clean-source check and uses its
`--force-delete` branch option for the exact published local branch. The remote PR branch survives.
Verify source, registration, local ref, runtime and generated config absence separately.
After successful retirement, repeat using the original absolute path; do not redirect through a surviving ref.

## Runtime-free qualification fixtures

An owning qualification caller can load `scripts/Tooling/bootstrap.php` and call
`YiiTooling\WorktreeRemoval::remove($primary, $exactCheckout, $expectedOid, runtimeFreeFixture: true)`. This is for generated local Git fixtures. The caller must establish ownership.
The guard requires absent remotes, application declarations, runtime settings and project Docker resources,
successful native inventories and absent effective removal hooks. The existing source, ancestry, consumer
and protection checks still apply. Retry only with the original absolute path. Published delivery and
application or QA environments use the Docker-first path above.

## Local QA and shared HTTPS

Prepare dependencies and start the exact isolated checkout using the commands above. For a browser smoke
check, use the loopback URL reported by `./bin/runtime docker compose ps`. To preview the same running
checkout through shared HTTPS, run from that checkout with an absolute path to a Fight Agent OS supplier
checkout that supports framework previews.

```sh
./bin/ingress certificate --certificate-action setup --supplier "$supplier"
./bin/ingress preview --supplier "$supplier"
```

Operate the shared supplier separately. In Herd mode, render the owned include after certificate setup
and before preview. For a single framework, use `./bin/ingress herd-config --supplier "$supplier"`.
For multiple frameworks, render all consumers together using the supplier's documented command.
Inspect, install, syntax-check and reload the owned Herd include explicitly. See
`docs/engineering/RESOURCE_LIFECYCLE.md` in Fight Agent OS for details.

The framework owns its HTTP service and readiness. Stop this checkout and its gateway together using
`./bin/down --worktree "$PWD"`. Remove its preview leaf explicitly with
`./bin/ingress certificate --certificate-action remove --supplier "$supplier"` after teardown.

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
starter does not choose a public domain for its users. DNS, trust and project leaf
preparation remain separate explicit operator operations.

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
It records the bound host, relay address and that container's Docker ID alias in `var/runtime/enrolled-preview.json`.
The file describes the current preview only; rerun `bin/up` or the Yii `bin/ingress preview` after recreating the relay.

PHP accepts the enrolled HTTPS scheme only when Nginx's native TCP peer matches the recorded address, that
alias still resolves to exactly the same address, and the Host exactly matches the binding. Forwarding headers
do not affect this decision, including on the published HTTP port. Yii's request and native absolute URL
generator use that scheme and authority. Native TLS remains valid; plain HTTP and unenrolled URLs are unchanged.
The local Docker operator and the selected checkout's private bridge members are trusted, as in Fight's
`docs/engineering/ingress-preview/README.md`. This is not production proxy configuration.

`bin/ingress` can use the same discovery pointer when `--supplier` is omitted. Standalone `preview` reads
`bin/local-domain status` instead of registering a name. It pins an existing binding, or delegates the
supplier's legacy `<project>.localhost` preview for a linked checkout with no binding, saved origin, or Fight
checkout marker. The supplier cannot pin the
absence of a binding, so finish any enrollment changes before running standalone preview. Yii does not report
an unexpected ready URL or replace its saved origin.
The supplier's local-domain plan/remove operation retires bindings explicitly
before source retirement; `bin/down` stops runtime but retains names for restart.
Project leaves cover the base and one-level wildcard; use explicit certificate
`renew`/`restore` and refresh affected gateways, preserving the shared CA.

This adapter rollout was authorized with Fight Agent OS TASK-00589 on 2026-11-10.
Only local tooling changes; no framework product capability or dependency upgrade.
Validate with native commands and this repository's full gate. Independent acceptance,
publication and live installation remain separate from implementation.
