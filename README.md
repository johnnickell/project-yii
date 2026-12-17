# Project Yii

Public Yii 3 application composition for Fight libraries. The starter consumes Fight Common and Fight AccessControl
only through their public Composer packages and keeps Yii configuration, dependency injection, HTTP, console, and
presentation composition local. [Account setup](docs/account-setup.md) records the current locked package versions, the
PostgreSQL operator procedure and its scope. The [earlier stable-package baseline](docs/stable-package-baseline.md)
records the historical starter qualification.

Prepare a checkout explicitly, then verify it:

```sh
./bin/up
./bin/composer install --no-interaction --prefer-dist --no-progress
./bin/build
```

Open <http://localhost:8088/> for the React document shell. To load the account pages, [prepare the console assets](docs/account-setup.md#prepare-the-console-assets) and use the verified HTTPS origin. GitHub Actions performs the same PHP preparation and delegates verification to `./bin/build` for pushes and pull requests targeting `develop`, `main`, and `release/**`.

## Commands

- `./bin/console list` runs the Yii-native console. See [account setup](docs/account-setup.md) for explicit
  PostgreSQL migrations, managed policy, first-administrator recovery, and manual invitation and password-reset
  delivery to local Mailpit.
- `./bin/phpunit` runs all configured PHPUnit suites in the running application container; pass `--testsuite Unit`
  for a focused run.
- `./bin/build` is the complete noninteractive quality gate used locally and by GitHub Actions. It requires the
  running `app` service and locked development dependencies; it never builds images or installs dependencies.
  Named PHP phases stop on the first failure. See [Contributing](CONTRIBUTING.md) for checks and coverage ownership.

This repository is MIT-licensed source, not a release or package-distribution claim. Do not add copied shared
source, credentials, production data, tags, Packagist publication, template enablement, or create-project
distribution without a separately accepted local TASK. Planning follows EPIC → TICKET → TASK; see
[the planning guide](planning/README.md) and [TASK Board](planning/tasks/BOARD.md).

## Container runtime refresh

The Dockerfiles pin PHP `8.5.14-fpm` and NGINX `1.30.6-alpine`. `./bin/up` refreshes both service builds with
`--pull` and starts the selected native Compose stack. Local builds map the image's non-root `systemuser`
account to the invoking host UID/GID, including hosted runners. Composer, verification and FPM create
dependency/cache files as that identity; preparation does not recursively change checkout ownership or
private per-project runtime configuration. New sibling paths can be qualified without moving legacy registrations
or main data. The non-root PHP image includes PCOV for coverage. Planning validation
uses PHP both on the host and in the image. `./bin/build` verifies the prepared running service and does not refresh images or
workers. Registry/Docker/build failures stop preparation rather than recreating services from stale images.
Existing services may still be running after a failed preparation; inspect them and retry after fixing access.
After a PHP pin update, use `./bin/up` to rebuild and recreate the services (`./bin/up --worktree "$PWD"`
for a linked checkout). A build-only run does not replace running workers. Check the running executables
with `./bin/exec php --version` and `./bin/exec php-fpm --version`. `./bin/build` checks the app's CLI PHP
before running or reusing the application gate; it requires PHP 8.5.14 or a later stable 8.5 patch.
Composer's compatibility platform is not a runtime version check.

For parallel registered checkouts use [local tooling](docs/engineering/LOCAL_TOOLING.md), which selects a
stable project per path and allocates a free loopback port. Ambient Compose project variables do not choose
the target. In an isolated checkout use `./bin/up --worktree "$PWD"`, inspect
`./bin/runtime docker compose ps`, and retire it with `./bin/down --worktree "$PWD"`. Use plain up/down
from the main checkout, whose normal port remains 8088. The normal build validates planning freshly and can
reuse its own qualifying application receipt; `--force` deliberately executes the unchanged complete gate.

PHP 8.5.14 includes the [fix for CVE-2026-115560](https://www.php.net/ChangeLog-8.php#8.5.13) first shipped in 8.5.13.
The startup INI still disables the unused `session.upload_progress.enabled` setting. Rebuild and recreate
workers after INI changes. Finite PHP/request limits remain enabled: base defaults are `memory_limit=128M`,
`post_max_size=8M`, `upload_max_filesize=2M`, and NGINX `client_max_body_size=1m`; FPM terminates requests after
60 seconds. These limits are not a substitute for patched runtimes. No container memory cap is configured here.

## Deployment security

Configure these environment variables in every deployment: `FIGHT_HMAC_PUBLIC` for the nonblank HMAC identity,
`FIGHT_HMAC_PRIVATE` for the 32-byte hexadecimal HMAC secret, and `FIGHT_JWT_SECRET` for the 32-byte hexadecimal
JWT secret. JWT encoding and decoding use `HS256`.

See [local Docker, worktree and build-cache operations](docs/engineering/LOCAL_TOOLING.md) for explicit main/worktree selection, guarded teardown and fresh versus reused gate evidence.
