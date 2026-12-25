# Local tooling and build evidence

Use the registered [Agent OS project command](https://github.com/johnnickell/fight-agent-os/blob/develop/docs/engineering/PROJECT_ENVIRONMENTS.md) for new Yii environments. It owns checkout placement, Compose identity, HTTPS activation and retirement. Yii owns its Compose files, host-user image build, service health and build phases. Do not set ambient Compose variables to select a target.

Install `fight-project` and register the canonical Yii Git root as `project-yii` using that runbook. The offline planning and OpenAPI comparison wrappers use the [shared API 1 PHP kit](https://github.com/johnnickell/fight-agent-os/blob/develop/docs/engineering/LOCAL_TOOLING.md#shared-php-tooling-api-1), Git and `jq`, not system PHP, Python or the app image. For hosted verification, the pinned shared action selects the kit; configure the approved `FIGHT_TOOLING_KIT` override until the supplier promotes a compatible channel. Existing installations and incomplete operations stay with their original owner and tools.

## Select the checkout

Use explicit `--main` or a TASK ID. A bound Pi worker uses `fight_project` for its assigned lifecycle operations rather than running a second starter. `status`, `logs` and `worktree` do not start services or enroll a route. `output` reports the selected host output path without creating it. The supplier supports both registered layouts. Do not change the placement default as part of this adoption or move existing source or runtime. Selecting a registered external checkout does not qualify default allocation.

```sh
fight-project project-yii status --main
fight-project project-yii status TASK-NNNNN
fight-project project-yii up TASK-NNNNN
# In the registered TASK checkout, after up:
./bin/composer install --no-interaction --prefer-dist --no-progress
./bin/build
./bin/runtime output
```

`./bin/up`, `./bin/down` and `./bin/runtime` delegate explicit selections. Application wrappers in a registered checkout bind `exec` and `output` to that exact checkout; they never start services or retry on main. The `app` service runs PHP 8.5.14 or a later stable 8.5 patch. Startup maps the image's account to the host owner, refreshes image builds using Docker's layer cache, and waits for FPM before starting Nginx. It does not install Composer dependencies. For local HTTP, web publishes a loopback-only port, allocated dynamically unless `PROJECT_YII_HTTP_PORT` is set in the selected checkout's `.env`. The main checkout can set `PROJECT_YII_HTTP_PORT=8088` to retain that address. HTTP is not proof of account HTTPS readiness.

## Verification and output

`./bin/build` uses the shared selector with the local `develop` comparison and includes staged, unstaged and untracked files. Changes confined to recognized planning records/views run offline planning and whitespace validation only. Mixed changes, an unknown comparison, or an unchanged checkout run the application gate fresh. CI uses the same selector against the checked-out event candidate. It prepares Docker and dependencies only after planning passes and only for the application gate.

The application gate fails at the first failed phase. It does not install or update packages, reuse application results, or accept `--force`. Reuse existing dependency downloads and Docker layers, not old test results. Unit-only Clover and PHPUnit JUnit reports are under `coverage/` in the directory reported by `./bin/runtime output`. Generated task output is disposable; save needed results in the canonical TASK run before retirement. Old logs, receipts and active operations remain at their original locations; they do not qualify a fresh result.

## Record a detached build

From the assigned checkout, set `task_run` to the exact canonical `.runs/tasks/TASK-NNNNN/runs/<run-id>/` directory. Reserve the capture before launching `screen`:

```sh
(
  umask 077
  capture=$(mktemp -d "${task_run:?Set task_run to the selected TASK run}/gate-screen.XXXXXXXX") || exit 1
  printf 'Build capture: %s\n' "$capture"
  screen -dmS "yii-${capture##*.}" /bin/zsh -lc '
    umask 077
    ./bin/build > "$1/build.log" 2>&1
    print -r -- $? > "$1/build.exit"
  ' zsh "$capture"
)
```

Inspect the matching log and exit file. Only exit `0` with the expected phases is a pass. A timeout, missing exit file or partial log is not a result. Check the original process before restarting; use a new capture for a new invocation.

## Exact-revision QA fixtures

Independent QA uses the reviewed commit and the coordinator's disposable `qa/task-nnnnn/FULL_OID` registration. Use the bound `fight_project` tool with the fixture path for its lifecycle, not the delivery checkout. Keep evidence outside disposable source and output. Do not import main data, start shared services, create an enrollment or substitute an HTTP result for an HTTPS scenario. For authorized enrolled QA, use only a matching disposable binding in an existing trusted enrollment and follow the shared runbook for guarded retirement. See [QA ownership](../../planning/agents/shared-workflows.md#qa-ownership).

## Retire the selected environment

`stop` keeps the selected storage and checkout for restart. Bound Land records exact publication and uses `down` from outside the task checkout. It retires the selected Compose resources, disposable storage and owned routes before removing eligible source and local Git registration. It does not remove the remote branch, base-owned Build evidence, main storage or external volumes. Repeat an interrupted operation on the same installation and target, not another executor. Do not add a Worktrunk teardown hook or use manual source deletion. `down --main` preserves persistent data and source.

## Automatic local domain registration

The Agent OS domain supplier owns enrollment, DNS, trust and binding retirement. Yii's managed `up` uses an existing selected binding, if any; it cannot enroll one. Do not infer a URL from a TASK or hostname. Use the runbook's verified `urls` for qualified previews. The managed URL check does not establish that Yii recognized the request as HTTPS. See [local QA and shared HTTPS](#local-qa-and-shared-https).

## Local QA and shared HTTPS

New managed environments need the [shared relay identity contract](https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/docs/engineering/PROJECT_ENVIRONMENTS.md#recognize-https-behind-a-preview-relay). For enrolled verification, select that merged revision for both the launcher and ingress supplier. Do not move an existing enrollment or switch the installation of an allocated runtime.

Yii mounts only the selected primary record directory at `/run/preview-identity`, read-only in PHP and outside the public document root. The checkout bind hides `var/preview-identity` and `var/worktrees` inside PHP so neither main’s identity nor legacy TASK output is writable through `/app`. Only `coverage/` and `reports/` from the selected output directory are writable under `/output`. An unbound or not-yet-ready preview has no record; ordinary HTTP stays available. For each request, Yii accepts native TLS or requires the record to match Host and the immediate TCP peer, and the exact Docker DNS name to resolve only to that peer. Missing, invalid or stale proof does not establish HTTPS. Forwarded headers are not proof. See the [managed runtime ownership diagram](managed-runtime-flow.md) and [TASK-00048](../../planning/tasks/00048-TASK.md) for the current adoption and its remaining checks.

## Recover an enrolled binding retirement

An older Yii allocation, saved locator or interrupted enrolled operation stays on its original revision and supplier. Use the original [Yii recovery procedure](https://github.com/johnnickell/project-yii/blob/b3294a2a2c1d4650218c09f6efbc81a61d2df429/docs/engineering/LOCAL_TOOLING.md#recover-an-enrolled-binding-retirement) without migrating active settings or replacing missing proof. An empty inventory is not retirement proof. For a managed allocation, missing or invalid supplier proof holds enrolled source removal, not independently eligible Docker teardown. The supplier's private Human QA lifecycle remains separate and is not executed by Yii's wrappers.

## Inventory old evidence without moving it

Historical evidence and locators are not generated by these wrappers. For any separately authorized inventory or relocation, follow the [historical evidence procedure](https://github.com/johnnickell/project-yii/blob/b3294a2a2c1d4650218c09f6efbc81a61d2df429/docs/engineering/LOCAL_TOOLING.md#inventory-old-evidence-without-moving-it) for those paths. Do not reclassify active operations or move old receipts as part of a build.
