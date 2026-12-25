# Local web runtime

Use [local tooling](engineering/LOCAL_TOOLING.md) to start and inspect the exact main or TASK environment. Nginx serves the Yii front controller through the healthy PHP-FPM `app` service. `./bin/exec php -v`, `./bin/composer`, `./bin/console` and `./bin/phpunit` use that running service from its checkout. `./bin/build` runs offline planning and the selected application checks; it does not start Docker or install dependencies.
