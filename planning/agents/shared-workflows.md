# Shared engineering and workflow binding

For execution and substantive planning, use the installed Agent OS guidance by default with the Yii substitutions
below. [AGENTS.md](../../AGENTS.md), [architecture](../../ARCHITECTURE.md), accepted local records and
[planning conventions](../CONVENTIONS.md) own target policy. This binding adopts instructions, not a claim that
all existing code conforms. For read-only next, use only AGENTS' routing entry and
[lightweight routing](../CONVENTIONS.md#lightweight-work-routing); do not preload this document.

## Resolve sources, not installations

The invoked skill's supplied location identifies the **provider**; the selected Git repository identifies the
**target**, always Yii here. Resolve provider links relative to that actual skill, including nested references.
Never select provider planning because IDs happen to match. Keep shared resources at the provider; do not copy
skills/catalogs, add symlinks, guess a private checkout path or change settings to find them.

These are source locators relative to the resolved provider root, not paths inside Yii:

| Shared authority | Provider resource to load when applicable |
| --- | --- |
| Target/context resolution | `docs/engineering/PROJECT_CONTEXT.md` |
| Engineering defaults and focused quality checks | `docs/engineering/STANDARDS.md`, `docs/engineering/QUALITY.md` |
| Implementation and readable next-step handoffs | `docs/engineering/EXECUTION.md`, `docs/engineering/HANDOFFS.md` |
| Independent acceptance, behavioral QA and publication | `docs/engineering/REVIEW.md`, `docs/engineering/QA.md`, `docs/engineering/LANDING.md` |
| Coordination, roles and evidence layout | `.pi/skills/build/SKILL.md`, `docs/engineering/TEAM.md`, `docs/engineering/SCRATCH.md` |
| Native workflow selection and authority | `harness/pi/WORKFLOW_RULE.md` |

Follow the owning skill's references on demand, not a mandatory preload of every checklist. A missing optional
profile/CONTEXT alone is not a blocker. For a missing required skill, template or source, name the exact logical
resource, affected action and provider/target owner; hold that action. Do not invent a fallback or install it.
An unresolved conflict needs the local requirement owner's decision, not a silent weakening of accepted policy.

## Engineering applicability and exceptions

Apply shared ownership/layering, human-first deep interfaces, constructor injection, CQRS intent/fact naming,
safe transport Views/errors, server-side authority, PHP/naming and meaningful contract-test principles.
Dependencies point Adapter → Application → Domain where owned layers exist. Use public package contracts directly;
no aliases around package use cases, bypassed configured buses or speculative handlers/layers for symmetry.
Changes require an accepted local TASK, not a standards-driven bulk refactor.

Yii's [architecture](../../ARCHITECTURE.md) and [domain boundary](domain.md) replace provider application ADR,
foundation and composition examples. Yii owns configuration providers, DI, native routing, HTTP/console entrypoints,
Twig and selected adapters. Do not import Slim Action registration, Symfony Console composition, provider container
modules, PostgreSQL, frontend, TLS/export setup or managed-runtime assumptions. Shared separation of policy,
orchestration and presentation applies without requiring provider file layouts or renaming public contracts.
No local ADR is implied by a provider ADR; propose a scoped local decision when one is actually needed.

**Stronger Yii test policy:** retain exact **100% Unit-only owned-production statement coverage**, including missing
source-file and coverage-ignore rejection, without baselines or suppressions. Combined-suite coverage or the
provider's practical Adapter target cannot substitute. Product suites protect owned PHP contracts and meaningful
package integrations, including PHP providers and composition declarations in the denominator. The requirement
owner clarified for TASK-00009: “wiring-only means bin/* scripts or infrastructure tests, not PHP code. Cover the
PHP code”. Direct tests of those PHP contracts are permitted; do not exclude or manipulate PHP source coverage.
Do not test wrappers, infrastructure/tooling, planning/build/coverage/static-analysis mechanisms, tests of tests,
receipts or framework certification in product suites. Validate those directly with their owning commands;
never seed invalid planning/source fixtures to prove detection. A genuinely distinct acceptance conflict needs
its files, evidence and owning TASK recorded, not revival of the resolved PHP-provider hold.

[TASK-00008](../tasks/00008-TASK.md) owns stable packages/PHPCS compatibility;
[TASK-00009](../tasks/00009-TASK.md) owns gate/test-tooling replacement, including obsolete machinery retirement.
Instruction adoption repairs neither. Do not restore certification infrastructure or historical candidate lanes.
[bin/build](../../bin/build) verifies in the running Compose `app` service through named fail-fast PHP phases.
Prepare explicitly with `./bin/up` and `./bin/composer install --no-interaction --prefer-dist --no-progress`.
The gate never builds images or installs dependencies. It retains planning, FPM, Composer validation, PHP syntax,
PHPCS, PHPStan, Deptrac, Rector and all configured PHPUnit suites once. Unit `CoversClass` attribution alone
contributes to exact coverage; boundary/journey suites declare `CoversNothing`. PHPUnit includes uncovered `src/`
files and disables coverage-ignore metadata; the gate rejects ignore directives and uses the installed standard
`coverage-check` at 100. Disposable no-dev installation/boot is retired, not equivalent to the retained dev-graph
HTTP/console journeys. Keep runtime/tool caches in `var/`; do not import provider cache paths.

## Test quality and suite balance

Require **100% Unit-only line coverage** of owned unit-testable production behavior. Report the source
denominator, covered/total executable lines, driver and exact justified exclusions; include unexecuted source.
Generated/vendor code and non-behavioral composition may have explicit, justified exclusions. Do not exclude
difficult behavior or simple DTOs to reach the number. Integration/Functional hits cannot fill Unit gaps.
Report branch coverage separately where available. Missing proof or a result below 100% is an unmet requirement,
not a pass. Preserve existing stronger gates; identify missing enforcement and its bounded correction honestly.
This guidance alone does not change the gate or establish a coverage result.

Retain the stronger exact Unit-only statement gate above, covering all `src/` without source exclusions,
including owned PHP providers/composition. Report line coverage explicitly rather than renaming statements;
qualify any missing line enforcement separately.

Test one behavior with clear setup, one execution and preferably one assertion. A few related assertions may
prove one outcome; do not split cohesive checks or hide them in a giant Boolean expression to satisfy a count.
Use the clearest helper: `self::assertSame(20, $total)` for an exact value, `self::assertTrue($allowed)` for a
Boolean. Expected values must come from the contract, not copied production output. Names and whitespace can
show Arrange/Act/Assert or Given/When/Then; redundant phase comments are unnecessary.

Immutable Commands, Events and Queries carry important contracts. Test meaningful assignment, defaults,
validation and transformations; do not discard them because they are small or repeatedly test PHP guarantees.
Look for tautological tests (assertions guaranteed by their own setup), duplicated scenarios and assertions
that would pass after the protected behavior broke. Before removing a test, identify its unique protection
and retain equivalent proof. Remove redundant comments while preserving required docblocks and useful reasons.

Review the suite against roughly **1000 Unit : 100 Integration : 10 Functional** expanded runnable cases,
including data-provider cases; report skipped cases separately. This is a review guide, not a quota or a
coverage ratio. Unit tests isolate behavior without real databases, filesystems, networks or processes;
Integration tests prove real boundaries; Functional tests cover critical journeys and smoke behavior.
Classify by actual behavior, not folder names. Record counts and measured runtime, use the cheapest boundary
that proves the contract, and explain risk-based or small-project exceptions. Never pad Unit counts, relabel
slow tests or delete unique security, concurrency or external-contract protection to meet the ratio.

Do not add tests proving that Deptrac, PHPStan, wrappers, build/planning tools or test infrastructure detect
seeded failures. Validate tooling directly with its owning command. Focused mutation analysis of application
code is allowed: it checks whether assertions detect changed behavior, not whether a quality tool works.
It is optional, not an automatic dependency installation or routine gate. Measure its runtime; surviving
mutants can be equivalent code or missing assertions and are not a test-deletion list.

## Target resource substitutions

| Provider reference or need | Yii-owned source/substitution |
| --- | --- |
| README, architecture, foundation, ownership ADR, product context | [README](../../README.md), [ARCHITECTURE](../../ARCHITECTURE.md), accepted selected EPIC/TICKET/TASK and relevant [ADRs](../adr/README.md); no `planning/FOUNDATION.md` is required or fabricated |
| Planning, Board, phases and completion | [README](../README.md), [CONVENTIONS](../CONVENTIONS.md), [Board](../tasks/BOARD.md), [Roadmap](../ROADMAP.md), [Wayfinder inventory](../wayfinder/README.md); map tables/frontiers are authored locally, not provider-generated |
| EPIC / TICKET / TASK templates | Local [EPIC](../epics/_EPIC_TEMPLATE.md), [TICKET](../tickets/_TICKET_TEMPLATE.md), [TASK](../tasks/_TASK_TEMPLATE.md) templates; check live/archive identity allocation |
| Wayfinder map / decision templates | Local [map](../wayfinder/_MAP_TEMPLATE.md) and [decision](../wayfinder/tickets/_WAYFINDER_TICKET_TEMPLATE.md); apply [map-wide planning order](../CONVENTIONS.md#map-wide-planning-order) |
| PR body template | No local `.github/pull_request_template.md` exists. Use the body contract below, not a provider application's template |
| Runtime, checks and setup | [Contributing](../../CONTRIBUTING.md), [runtime refresh/isolation](../../README.md#container-runtime-refresh), repository `./bin/build`, `./bin/phpunit`, `./bin/up`, `./bin/down`, `./bin/composer`, `./bin/exec` |
| QA report template and review schema | Resolved provider `docs/engineering/QA_REPORT_TEMPLATE.md` and `REVIEW.md`; substitute Yii identity/requirements and canonical base-owned paths |

The PR body states scope/behavior, TASK and accepted candidate, verification commands/counts/warnings, independent
Review/QA identity and evidence, limitations, and pending publication/checks/human review. Use an accessible,
sanitized Before/After table only for applicable visual evidence; non-visual work records behavioral evidence and
visual N/A. Local ignored paths alone are not published PR evidence. Title: `TASK-NNNNN — <TASK title>`, base:
the live-default/policy-bound target below. Missing publication/upload capability holds that effect; never invent a URL or commit private evidence.

Before routing, run offline read-only `./bin/planning-check`. Land owns
[publication closeout](../CONVENTIONS.md#publication-closeout): accepted TASK/eligible-parent/current-doc closure
and exact live own PR/repository/default/base/head/remote validation at intake, pre-publication and final handoff.
Keep actual PR URL as publication history and live delivery/cleanup results in durable ignored receipts and the
actual PR, not tracked markers/tables, a persistent pending-merge queue or recurring post-merge planning chore.
Preserve historical acceptance/publication and independent reports. Human merge stays separate; preserve open-PR
remote heads. Unknown/conflicting identity holds the affected action, never inferred acceptance/merge. Planning
checks/build stay offline; routing never queries historical PRs or dispatches delivery.

For delegated stages, the coordinator records a private reusable project context: exact target/provider resources,
Git root/remote/common directory, selected checkout/canonical base, branch/base/head, local records/templates,
substitutions/exclusions, commands, completion/hosted policy and evidence paths. Every fresh child reads that
context and target instructions before its provider skill, verifies Git identity, and applies these substitutions
through nested references. A changed target, binding or requirement needs reconciled context/evidence first.

## Bound target and required retirement

Before reconciliation, immediately before publication, and at final handoff, follow the resolved provider's
`docs/engineering/LANDING.md#bind-the-publication-target` procedure. Run the provider-owned `bin/bind-land-target`
with `--root` set to the selected Yii checkout and `--policy develop`. If the subject PR exists, also pass its exact
URL as `--pr` and its intended head branch as `--head`. Retain the binding result in the ignored delivery receipt
and use the verified base throughout. If binding fails or the live default, policy, or PR target disagrees, stop
publication and report the conflict. Do not fall back to a stale `origin/HEAD` or silently retarget the PR.

Consume the provider's `docs/engineering/LANDING.md` cleanup-only intake, inventory/preservation, live-consumer,
Git/Docker retirement and postcondition/resume contract (TASK-00534 plus qualified TASK-00537), alongside Yii's
gates. Publication, document synchronization and eligible local retirement are separate required obligations;
held resources mean incomplete cleanup. Verified merged cleanup-only needs no metadata correction PR or repeated
acceptance gate. Discover orphan stacks independently of worktrees with source/path/topology/data corroboration.
After worker exit continue from the safe checkout with original model/ledger/authority; preserve active sessions.
Positively qualify Docker VM read-only sharing against all containers (including stopped), parent mounts, host
cwd/writers and stable preservation manifests. Unknown readers hold; never stop the shared VM. Preserve active,
dirty/shared resources, independent reports, credentials and durable data. Capture exact creating-container
mounts and named/image-anonymous volume creation provenance before creator removal. Inventory task-created
versus merely used/shared containers, networks, volumes, images and caches with size, discard authority,
dependencies and disposition. Reobserve exact identity and all consumers, including stopped ones, before each
normal exact effect; unknown/shared/durable/excluded or denied inspection holds without force/prune, shared
shutdown or suppressed cleanup errors. Resume only missing authorized effects and verify actual absence/
preservation with finite recovery actions.

## Skill entry points and boundaries

Use supplied skill/package metadata to locate `.pi/skills/<name>/SKILL.md` at the provider. Skills are guidance,
not permissions. Load the full skill when invoked; recommendations only need its available synopsis/binding.
`next` and `build` have `disable-model-invocation: true`: explicit operator commands are supported even when
omitted from the automatic skill list. If not discoverable, ask for the owning skill's supplied location or
operator-authorized one-process `--skill` loading; do not copy/install it or silently invoke it.

| Category | Target-bound handoff / stop boundary |
| --- | --- |
| `next` | Bounded local routing, one read-only validator, all active work or first executable ready TASK; recommend and stop. It grants no Build/work authority |
| `work`, `review`, `qa`, `land`, `build` | Follow the delivery section below and the owning provider contracts; target identity never changes |
| `grill`, `to-tickets`, `to-tasks` | One approved EPIC interview, accepted requirement decomposition, then accepted vertical TASK decomposition; local templates/approval checkpoints, no implementation side effect |
| `wayfinder`, `fix` | One authored unblocked decision, or bounded diagnosis/proposed standalone bug TASK. Decision closure/draft diagnosis is not implementation acceptance or repair authority |
| `adopt`, `audit`, `architecture`, `security-audit` | Scoped comparison, assessment or options against accepted Yii rules/public contracts; disclose sampling/uncertainty. No source repair, automatic records, scanner install or publication |
| `research` | Cited primary-source evidence to the owning local decision; durable Wayfinder notes in `planning/wayfinder/research/`, task execution evidence in canonical task runs |
| `design`, `prototype`, `design-review` | Disposable evidence under `.runs/prototypes/<scope>/`, separate independent design verdict; no production promotion or implementation authorization |
| `graphify` | Existing graph is derived navigation, not planning/source authority. Verify claims in source; no implicit graph build, hook/watch setup, install or external processing |
| `writing-for-agents` | Required for instruction edits; reconcile callers/authorities, precise triggers/stops, direct normal/failure walkthroughs and readable handoffs |
| `release` | Unavailable for mutation without separately accepted local release scope and explicit effect authority; no tags, signing, Packagist, template/create-project enablement or deployment |

## Canonical evidence and delivery

Resolve the canonical base through Git common-directory and registered-worktree metadata, not a matching remote
or guessed directory. The [local evidence layout](../CONVENTIONS.md#execution-evidence) supersedes the old dated
coordinate-build rule **for new runs only**. Never relocate, delete or rewrite historical/in-flight evidence to
conform. Work, Build, Sync and Land reuse exact selections and follow the [local layout and rollout rules](../../docs/engineering/LOCAL_TOOLING.md#select-the-checkout).
Keep generated runtime at its pinned path and reports in canonical `.runs/`. Work and Land append to the exact
TASK run named by the Build/Sync ledger. A fresh session starts from the canonical base and that ledger, not
from a retired checkout, a direct TASK folder or a separate Land tree. If the ledger or handoff is missing,
unreadable or names a different subject, stop and ask its owner; keep older evidence readable in place.
Preserve another owner's reports and unrelated checkout changes.

To adopt the compatible provider, follow `harness/pi/README.md#install` in the reviewed Agent OS provider.
For the standard personal install, use its `./bin/install-harness` and `./bin/install-harness --check`; for a
user-managed local package, use the provider's documented Pi install path. Confirm that the fresh process
loads one intended Fight engine and resolves the owning skills from the reviewed provider. Let existing
sessions finish or resume on their original installation and run. Verify the installed Work/Build/Sync/Land
paths on a disposable project before rollout; upstream source acceptance alone is not live qualification.
Do not copy provider skills into Yii, reinstall a live worker or update the allocation default as part of a TASK.

New TASK branches start at `develop` as `feature/task-NNNNN-<slug>` after explicit main-checkout versus isolated
worktree choice; preserve an existing authorized branch. Follow [local completion](../CONVENTIONS.md#automatic-parent-completion)
and explicit-only archiving. End handoffs with a concrete `Next:` command/owner using real IDs; a recommendation
never dispatches a stage.

- **Work:** implements only accepted scope, verifies and commits owned changes, then stops for independent Review.
  Read current canonical reports for revisions; missing reports are normal on first implementation.
- **Review:** an independent non-contributor writes canonical base `.runs/reviews/<TASK-ID>/review.md` atomically
  and reads it back. Use version 3 identity (TASK, branch, full base/head, status, verdict), separate Spec/Standards
  passes, every TASK criterion and evidence/limitations. Version 2 is usable only with matching identity/snapshot.
  Stale/wrong-subject/ambiguous reports need reconciliation or reassessment, never a guessed acceptance.
- **[QA](#qa-ownership):** independently challenges reviewed observable behavior, including executable instructions without a UI.
  Only QA writes `.runs/qa/<TASK-ID>/qa.md`, preserving run history and publishing initial INCOMPLETE for reruns.
  Verify subject/runtime, scenarios and evidence; PASS, FAIL, INCOMPLETE and criterion-specific N/A are distinct.
  Current FAIL beats an older accept/PASS; missing tools/proof is not N/A or a license to repair source.
- **Land:** after applicable independent acceptance and QA, performs authorized non-force publication/reconciliation
  and ownership-proven cleanup. Preserve report bytes and provenance bridges; semantic changes need new Review
  and affected QA. An explicit Land invocation authorizes its bounded publication, not approval, merge, force
  push, archive, release or deployment. Work/Review/QA alone never imply publication authority.
- **Build coordination:** explicit invocation delegates those stages, owned commits, non-force push/PR and suitable
  sanitized capture uploads for one TASK, not implementation by the coordinator or self-acceptance. Use the provider's
  `fight_build_stage` for each fresh role, including repairs and cleanup-only Land. If unavailable, hold that stage.
  Preserve the private base-owned `.runs/build/<TASK-ID>/` ledger/active lock.
  Record authority, checkout, exact pinned per-role models/thinking, sessions, reports, effects and continuation.
  Default allowance is five shared repair cycles (explicit positive allowance at most ten). Initial implementation
  is not a repair. Record consumption before repair; QA failure, fresh directories or resume never reset it.
  Reuse the original ledger/pins; reconcile uncertain child liveness before continuation. Exhaustion needs human
  authority; evidence recovery does not consume a repair but unchanged failures are a prerequisite hold.

Run focused owning checks, refresh authorized planning with `./bin/planning-check --write`, validate read-only,
run `git diff --check` and the full current `./bin/build` before each commit/PR. Use AGENTS' screen/log/exit-file
recipe for long runs, with unique TASK-owned names; only a real exit file `0` plus inspected logs proves a pass.
Record commands, counts, denominator, warnings, skips and omissions. A green gate is not independent acceptance.
Keep TASK in progress until acceptance and required verification are complete; closure rolls eligible TICKET/EPIC
parents up in the same operation, with refreshed views, not a separate closeout approval.

Land marks the TASK `done`, refreshes planning, and publishes the subject PR ready for human review. Convert an existing draft to ready. Verify the published head and ready state, report hosted CI as observed, and remove eligible task resources and the worktree in the same session. Required hosted checks gate merge.

## QA ownership

The independent Yii QA agent sets up authorized fixtures, runs the checks against the reviewed revision and collects
its own evidence. Use [Yii's exact-revision fixture procedure](../../docs/engineering/LOCAL_TOOLING.md#exact-revision-qa-fixtures)
when a disposable app is needed. Use browser or terminal automation, direct inspection and qualifying existing
evidence as appropriate. Record the setup, actions, observed results, refusal cases and sanitized artifacts in the
canonical QA report and its run. A person may preview voluntarily; Yii never requires them to run checks, watch a
session, return logs or screenshots, confirm a test result or waive missing proof. Provider examples for human QA
or operator previews do not define Yii acceptance.

If a required capability, environment or permission is unavailable, keep the affected scenario INCOMPLETE, not
PASS or N/A. Record the unverified behavior, impact, missing prerequisite, owner and next team action. Continue
independent checks that remain authorized. Ask the responsible owner for a prerequisite or decision, not for a
test result. Resume verification in QA after resolution. This rule grants no access and does not replace required
HTTPS, supplier proof, product or rollout decisions, independent Review, or human merge.

## Pi and optional harness capabilities

Harness installation and skill discovery are separate. The provider harness manifest may supply extensions but
not skills; no project-local `.pi/` copy is required. Resolve actual available skills from supplied metadata,
configured resources or explicit operator paths. Consult the installed Pi documentation for the active version
(`skills.md`, `packages.md`, `configuration.md`, `cli.md`, `security.md`; lifecycle: `extensions.md`, `json.md`).
Pi discovers context from its agent/working/parent directories, not arbitrary nested directories merely because
an agent reads their files. Follow explicit local references such as `planning/agents/`; do not assume auto-load.

Check `fight_workflow_status` or `/fight-workflow` for the selected skill, effect, TASK, mode and bound checkout.
Build requires the same TASK in default mode. When the checkout is unbound, pass the chosen registered checkout.
Inspect the skill and effect because Build and Sync both report phase `qa`. Preserve the operator’s tool policy
and OS permissions. A fresh role gets its own context. A workflow status or observer pane alone cannot establish
a child’s execution, actual model identity or independent Review/QA verdict.
