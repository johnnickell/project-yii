<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/assets/fight-dark.svg">
  <img src="docs/assets/fight-light.svg" alt="Fight Yii Starter" width="440">
</picture>

# Fight Yii Starter

[![Build](https://github.com/johnnickell/project-yii/actions/workflows/build.yml/badge.svg?branch=develop)](https://github.com/johnnickell/project-yii/actions/workflows/build.yml)
[![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)](composer.json)
[![Yii 3](https://img.shields.io/badge/Yii-3-334155)](composer.json)

Build a Yii application with a React client, native console commands and PostgreSQL account storage.
[Fight Common](https://github.com/johnnickell/fight-common) provides validation and messaging.
[Fight AccessControl](https://github.com/johnnickell/fight-access-control) handles identity and permissions.

[Quick start](#quick-start) · [Account setup](docs/account-setup.md) · [Local tooling](docs/engineering/LOCAL_TOOLING.md) · [Task board](planning/tasks/BOARD.md)

## Quick start

Install Docker with Compose and the [local tools](docs/engineering/LOCAL_TOOLING.md).
From the main checkout, run the following commands.

```sh
./bin/up --main
./bin/composer install --no-interaction --prefer-dist --no-progress
./bin/build
```

Prepare the [console assets](docs/account-setup.md#prepare-the-console-assets) and use the enrolled HTTPS origin for account pages.

## Invite the first local administrator

Follow the [account guide](docs/account-setup.md) to prepare the database and mail delivery.
On a fresh installation, replace the example address with your own.

```sh
./bin/console access:bootstrap:admin admin@example.com --confirm
```

Keep the User ID for recovery. The account stays pending until the recipient activates it.

## Development

| Command | Purpose |
| --- | --- |
| `./bin/build` | Run the selected checks |
| `./bin/phpunit` | Run PHP tests in the prepared checkout |
| `./bin/planning-check` | Check planning records offline |

## Deployment security

Configure these environment variables in every deployment: `FIGHT_HMAC_PUBLIC` for the nonblank HMAC identity,
`FIGHT_HMAC_PRIVATE` for the 32-byte hexadecimal HMAC secret, and `FIGHT_JWT_SECRET` for the 32-byte hexadecimal
JWT secret. JWT encoding and decoding use `HS256`.

See [local tooling](docs/engineering/LOCAL_TOOLING.md) for explicit selection, scoped retirement and build evidence.
