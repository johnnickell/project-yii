# Contributing

Read `AGENTS.md`, `ARCHITECTURE.md`, `planning/CONVENTIONS.md`, and the focused local planning rules before
proposing a change. EPICs own destinations, TICKETs own requirements, and TASKs own bounded implementation.
Create or update an accepted local TASK, choose the checkout with the maintainer, and branch from `develop` as
`feature/task-NNNNN-<slug>`. Keep work to a vertical slice and run `./bin/build` before requesting review.
After planning changes, run offline `./bin/planning-check --write` followed by `./bin/planning-check`.
[Land closeout](planning/CONVENTIONS.md#publication-closeout) owns independently accepted TASK/current-doc closure,
exact live own-PR/default/head/remote validation and eligible owned local Git/Docker/storage retirement. Human
merge remains separate, without a persistent delivery queue or recurring post-merge planning chore. Preserve
historical acceptance/publication and independent reports; keep live results in ignored receipts and actual PRs.
Routing never scans historical PRs; uncertainty holds the affected action, not inferred success.
Use the [shared workflow binding](planning/agents/shared-workflows.md) for installed skills, Yii resource substitutions,
canonical evidence and independent Review/QA/Land handoffs. A next recommendation does not authorize execution;
explicit Build delegates its bounded delivery stages, while work alone stops at a committed Review handoff.
No harness/skill installation, Jev enrollment, model change or OS isolation is implied.

For application work, start the selected checkout using [local tooling](docs/engineering/LOCAL_TOOLING.md),
then run `./bin/composer install --no-interaction --prefer-dist --no-progress` and `./bin/build`. Repeat installation
when the lock changes or dependencies are absent. Host planning uses the shared PHP kit. Composer, application
checks and FPM run as the mapped non-root user in the same application service.

## Verification contract

`./bin/build` checks planning offline. Planning-only changes also check whitespace and need no services or
dependencies. For other changes it runs the application phases fresh: runtime prerequisites, FPM, Composer
metadata/lock, platform requirements, PHP syntax, PHPCS, PHPStan, Deptrac, Rector and one PHPUnit invocation
covering all configured suites. It fails at the first failed phase. No frontend/browser suites are configured.
`./bin/phpunit`, `./bin/exec`, `./bin/composer` and `./bin/console` use the same running service. Runtime/tool caches
belong in `var/`; the Composer cache is `var/cache/composer`.

Coverage remains exact 100% of every owned-production `src/` statement, including PHP providers and composition
contracts. Direct Unit tests declare `#[CoversClass]`; Integration/Functional journeys declare `#[CoversNothing]`
and cannot inflate the report. PHPUnit includes uncovered source files and disables coverage-ignore metadata;
a direct grep phase rejects ignore directives. The installed `rregeer/phpunit-coverage-check` CLI enforces threshold
100 without rounded-percentage comparison. It also requires the reported method/element metrics to be complete.
There are no source exclusions, baselines, suppressions or custom coverage-report verifier. Validate tools with
their owning commands, not product tests or deliberately invalid fixtures.

TASK-00009 supersedes TASK-00005's disposable clean-clone one-command setup and separate `--no-dev` installation/
boot probe. The probe and bespoke verifier are removed. The retained HTTP/console, deployment-credential rejection
and adapter journeys exercise the development graph, **not** a production-only installation. No production-install
claim replaces that retired evidence. CI explicitly prepares the environment and lock, invokes the same gate, and
stops the environment even after failure. Local equivalence is not proof of actual hosted execution.

Do not publish tags, packages, templates, or distributions as part of a code change.
