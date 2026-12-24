# PHP standards checks

For PHP changes, run the existing formatter, dependency and Unit coverage checks, then review the boundaries that tools cannot judge. Use the [Yii workflow binding](../../planning/agents/shared-workflows.md#engineering-applicability-and-exceptions) for the shared standards and local exceptions. Run from the checkout you are evaluating. Prepare the selected checkout once using [local tooling](LOCAL_TOOLING.md#select-the-checkout) and `./bin/composer install --no-interaction --prefer-dist --no-progress`. Use normal `./bin/build` for the complete gate. Do not reinstall or run the suites again for qualifying evidence.

## Repeatable checks

| Check | Command, inputs and expected result |
| --- | --- |
| Fight formatting | `./bin/exec php vendor/bin/phpcs` applies the locked Fight Common ruleset through [phpcs.xml.dist](../../phpcs.xml.dist). It checks maintained PHP under `config/`, `public/`, `scripts/`, `src/`, `tests/` and root `rector.php`. Exit 0 means no diagnostics; errors or warnings fail. Vendor, `var/`, `.runs/` and Composer's regenerated `config/.merge-plan.php` are outside this scope. Compare `git ls-files '*.php'` when adding a maintained PHP path and extend the scope if needed. The PHP runtime, build and planning entry points are included in the `scripts/` scan; shell wrappers are not. |
| Inward dependencies | `./bin/exec php vendor/bin/deptrac analyse --no-progress --fail-on-uncovered` reads [deptrac.yaml](../../deptrac.yaml) and analyzes static class-like references from `src/`. Pass means no disallowed or uncovered dependencies. No baseline is used. Tests, config/entry scripts and vendor source are not analyzed as dependers. Inspect dynamic wiring, namespaced helper calls and declarations outside the three App namespaces separately. |
| Unit-only coverage | `./bin/build` runs PHPUnit once, with PCOV limited to `/app/src` and no exclusions within `src/`. Vendor, tests, and entry/tooling files outside `src/` are not in the coverage denominator. [phpunit.xml](../../phpunit.xml) includes unexecuted `src/` files and disables ignore metadata. Unit uses `CoversClass`; Integration and Functional use `CoversNothing`. The build rejects production ignore directives and applies the installed exact 100% threshold to `coverage/unit-clover.xml` in the selected runtime output (including method and element metrics). A failing gate, unmatched source file or class below 100% is not a pass. |

Domain can use itself, Fight Common and AccessControl Domain. Application can additionally use its own Domain, AccessControl Application and PSR interfaces; it cannot use Adapter. Adapter can use those layers, AccessControl Adapter and needed third-party libraries.

For the native PHP references it analyzes, Deptrac allows `DateInterval`, `DateTimeImmutable`, `DateTimeInterface`, `DateTimeZone` and `LogicException` in Domain. `LogicException` lets recovery fail closed on contradictory evidence. Application also allows `Closure` for injected callbacks. Adapter can use other built-ins, including `PDO`. Extend the inward list only for a needed pure PHP facility, not for filesystem, network or persistence access. The list restricts the referenced types, not what code does at runtime; review built-in function calls and dynamic access separately.

Deptrac matches namespaces rather than proving a symbol is a public package contract. For PSR it recognizes the installed packages' `*Interface` naming and the named Cache/SimpleCache exception interfaces; it does not treat helpers such as `Psr\Log\NullLogger` as inward contracts. Check the naming against installed PSR declarations when changing dependencies.

### Probe the dependency boundary

Use a copy of the configuration with only the scan path changed. This runs the same rules against disposable source in ignored `var/`, not against planted violations in the app or in a product test. Run from the checkout root after preparation:

```sh
(
  set -eu
  probe=$(mktemp -d var/deptrac-probe.XXXXXX)
  trap 'rm -f "$probe/probe.php" "$probe/deptrac.yaml"; rmdir "$probe"' EXIT
  php -r '$input = file_get_contents("deptrac.yaml");
    $config = preg_replace("~- \\./src\\R~", "- /app/{$argv[1]}\n", $input, 1, $changed);
    exit($changed === 1 && file_put_contents($argv[1]."/deptrac.yaml", $config) !== false ? 0 : 1);' "$probe"
  check() {
    ./bin/exec sh -c 'php vendor/bin/deptrac analyse --config-file="$1" --no-cache --no-progress --fail-on-uncovered --no-ansi' sh "$probe/deptrac.yaml"
  }
  write_probe() {
    printf '%s\n' '<?php' 'namespace App\Application;' 'final class DependencyProbe {' \
      "    public function __construct(private $1 \$dependency) {}" '}' > "$probe/probe.php"
  }
  write_probe '\Psr\Log\LoggerInterface'
  check
  write_probe '\Yiisoft\Di\Container'
  result=0
  check || result=$?
  test "$result" -eq 1

  cat > "$probe/probe.php" <<'PHP'
<?php
namespace App\Domain;
final class PdoProbe { public function __construct(private \PDO $dependency) {} }
final class DateProbe { public function __construct(private \DateTimeImmutable $dependency) {} }

namespace App\Application;
final class PdoProbe { public function __construct(private \PDO $dependency) {} }
final class DateProbe { public function __construct(private \DateTimeImmutable $dependency) {} }

namespace App\Adapter;
final class PdoProbe { public function __construct(private \PDO $dependency) {} }
PHP
  result=0
  check || result=$?
  test "$result" -eq 1
)
```

The first run must allow the PSR interface (exit 0, one allowed dependency). The second must report one `DependsOnDisallowedLayer` violation from `App\Application\DependencyProbe` to `Yiisoft\Di\Container` (exit 1). The third must report exactly two violations, `App\Domain\PdoProbe` and `App\Application\PdoProbe` depending on `PDO` (exit 1). Its three allowed dependencies are both inward `DateTimeImmutable` references and Adapter's `PDO` reference. All runs should have zero uncovered dependencies, warnings and tool errors. An installation error, missing fixture or generic nonzero exit is not evidence of rejection.

### Read line coverage without rerunning suites

Read the freshly generated or qualifying Clover report. Its `statements` fields are the executable-line counts for this report format. Use the project totals for the `src/` denominator and each class's own counts for the per-class result. `0/0` means no executable lines were attributed, not a measured percentage. Match all current `src/` PHP files to Clover records and investigate any absent class or file. This is an inspection of the existing report, not a second coverage gate:

```sh
./bin/exec php <<'PHP'
<?php
$report = simplexml_load_file('/output/coverage/unit-clover.xml') ?: exit(1);
foreach ($report->xpath('//class') as $class) {
    printf("%s %s/%s\n", $class['name'], $class->metrics['coveredstatements'], $class->metrics['statements']);
}
$metrics = $report->project->metrics;
printf("src lines %s/%s\n", $metrics['coveredstatements'], $metrics['statements']);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('/app/src'));
$reported = array_map(static fn ($file) => (string) $file['name'], $report->xpath('//file'));
foreach ($files as $file) {
    if ($file->isFile() && $file->getExtension() === 'php' && !in_array($file->getPathname(), $reported, true)) {
        printf("Missing from Clover: %s\n", $file->getPathname());
    }
}
PHP
```

PCOV does not report branch coverage. Inspect assertions for meaningful outcomes, not just execution. Read expanded suite counts and skips from `coverage/phpunit-junit.xml` in the selected runtime output. About 10 Integration cases per 100 Unit cases and 10 Functional per 100 Integration is a guide, not a quota; classify cases by what they exercise, not by folder name.

## Source review and migration

Use these traces as starting points. Record **aligned**, **gap**, **scoped exception** or **unverified** with the actual revision, path and evidence. Do not infer conformance from a green gate.

| Rule | Current evidence and follow-up |
| --- | --- |
| Ownership, SOLID, DDD and CQRS | **Aligned slice:** [`FirstAdministratorBootstrap`](../../src/Application/AccessControl/Bootstrap/FirstAdministratorBootstrap.php) owns the first-administrator orchestration. [`FirstAdministratorReservationStore`](../../src/Domain/AccessControl/Bootstrap/FirstAdministratorReservationStore.php) owns the reservation contract. Neither depends on Yii; the managed policy, User, Role and commands remain owned by the released package. Other account use cases continue to use the package directly. |
| DI, naming and encapsulation | **Aligned sample:** `ConsoleDocumentAction` injects `AccountShellResponder`, which receives a `TemplateEngine` that can render the configured or built-in shell. **Scoped exception:** `ProviderContext` keeps its public readonly `root` and `parameters` as its existing composition-only input contract. It does not expose mutable state or participate in Application or Domain. |
| Native HTTP route, validation and permission | **Aligned:** `RoutingProvider` declares native routes. On matched account routes the origin check runs before the action. Cookie mutations verify CSRF before reading the body. Password change instead checks live bearer authority under the writer lock, admits JSON transport and charges its attempt budget before decoding. Both paths validate against the action's `Validation` metadata before dispatch. The current operations use public, invitation, session or bearer-self admission, not a named protected Permission. `RequiresPermission` has no applicable route until protected authority is adopted under WF-006. The SPA document fallback is public HTML with no submitted input or API operation. |
| Console dispatch and typed IDs | **Aligned sample:** `scripts/console.php` registers the Yii console and binds commands via `AccountConsoleProvider`; `AccountPolicyCommand::execute()` admits preview or confirmed apply, maps versioned input and calls the query or command bus once. **Scoped exception:** `FirstAdministratorCommand` requires a trusted operator and exact email confirmation, not a pre-existing administrator permission. `FirstAdministratorBootstrap` generates a `UserId` and commits the typed reservation before passing that ID into `InvitePendingUser`. Bootstrap can dispatch invitation and role assignment as separate recoverable writes; don't collapse them into one dispatch. Migration and invitation delivery are operator commands, not protected HTTP actions. No local MCP entry is established; inspect `scripts/`, `config/`, and `src/Adapter` before claiming one. |
| Separate orchestration from persistence | **Aligned:** the bootstrap coordinates independent package commits via the reservation store, which uses the existing PostgreSQL fence. `FirstAdministratorRecovery` checks typed reservation and package evidence in Domain, without PostgreSQL row keys. `Adapter/Persistence/Account/Repository` holds account repositories; `Adapter/Mail/Account` contains the Mailpit transport with its existing grant verification. Trace the unchanged commit, acknowledgement and recovery sequence with `FirstAdministratorFlowTest`. |
| Test placement and behavior | `FirstAdministratorCommandTest` is under `Unit/Adapter/Console`. The deliberately cross-layer `FirstAdministratorFlowTest` uses connection and command doubles to verify the durable handoffs and interruption recovery. Those tests do not substitute for live PostgreSQL checks. |

The formatting migration in this slice changes the maintained config, web bootstrap and Rector formatting without changing the provider map, route parameters, HTTP/console contracts or published packages. The remaining examples above are review and migration evidence, not authority for a bulk refactor.
