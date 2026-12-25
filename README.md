# Project Yii

Public Yii 3 application composition for Fight libraries. The starter consumes Fight Common and Fight AccessControl
only through their public Composer packages and keeps Yii configuration, dependency injection, HTTP, console, and
presentation composition local. [Account setup](docs/account-setup.md) records the current locked package versions, the
PostgreSQL operator procedure and its scope. The [earlier stable-package baseline](docs/stable-package-baseline.md)
records the historical starter qualification.

Install the [shared local tools](docs/engineering/LOCAL_TOOLING.md), then prepare the selected checkout and verify it:

```sh
./bin/up --main
./bin/composer install --no-interaction --prefer-dist --no-progress
./bin/build
```

To use <http://localhost:8088/> for the local React document shell, set `PROJECT_YII_HTTP_PORT=8088` in the main checkout's `.env` before startup. Account pages require [console assets](docs/account-setup.md#prepare-the-console-assets) and a qualified HTTPS origin. GitHub Actions runs the same gate for pushes and pull requests targeting `develop`, `main`, and `release/**`.

## Commands

- `./bin/console list` runs the Yii-native console. See [account setup](docs/account-setup.md) for explicit
  PostgreSQL migrations, managed policy, first-administrator recovery, and manual invitation and password-reset
  delivery to local Mailpit.
- `./bin/phpunit` runs all configured PHPUnit suites in the running application container; pass `--testsuite Unit`
  for a focused run.
- `./bin/build` validates planning offline and runs selected application checks fresh in the prepared `app`
  service. It never builds images or installs dependencies. See [Contributing](CONTRIBUTING.md) for checks and coverage.

This repository is MIT-licensed source, not a release or package-distribution claim. Do not add copied shared
source, credentials, production data, tags, Packagist publication, template enablement, or create-project
distribution without a separately accepted local TASK. Planning follows EPIC → TICKET → TASK; see
[the planning guide](planning/README.md) and [TASK Board](planning/tasks/BOARD.md).

## Container runtime refresh

The Dockerfiles pin PHP `8.5.14-fpm` and NGINX `1.30.6-alpine`. Use `fight-project project-yii up` with an exact
TASK ID (or explicit `--main`) to refresh images and start the selected stack. `status` inspects it without
starting services. The image maps the non-root app user to the host owner; the build verifies the running PHP
version and Unit coverage but does not refresh images or workers. See [local tooling](docs/engineering/LOCAL_TOOLING.md)
for isolated checkouts, output, and retirement.

PHP 8.5.14 includes the [fix for CVE-2026-115560](https://www.php.net/ChangeLog-8.php#8.5.13) first shipped in 8.5.13.
The startup INI still disables the unused `session.upload_progress.enabled` setting. Rebuild and recreate
workers after INI changes. Finite PHP/request limits remain enabled: base defaults are `memory_limit=128M`,
`post_max_size=8M`, `upload_max_filesize=2M`, and NGINX `client_max_body_size=1m`; FPM terminates requests after
60 seconds. These limits are not a substitute for patched runtimes. No container memory cap is configured here.

## Deployment security

Configure these environment variables in every deployment: `FIGHT_HMAC_PUBLIC` for the nonblank HMAC identity,
`FIGHT_HMAC_PRIVATE` for the 32-byte hexadecimal HMAC secret, and `FIGHT_JWT_SECRET` for the 32-byte hexadecimal
JWT secret. JWT encoding and decoding use `HS256`.

See [local tooling](docs/engineering/LOCAL_TOOLING.md) for explicit selection, scoped retirement and build evidence.
