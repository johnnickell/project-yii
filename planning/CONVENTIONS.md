# Planning Conventions

## Lightweight work routing

For “what’s next?”, run `./bin/planning-check` once and read the [Board](tasks/BOARD.md).
Report human decisions and active work first. Otherwise recommend the first authorized, unblocked
ready TASK in Board order. If none qualifies, identify the first hold and what clears it.
Open only the records needed to explain the choice. A recommendation does not start work.

## Publication closeout

Land closes independently accepted TASKs, eligible parents and applicable current Board/Roadmap/README/docs
during delivery under the [workflow binding](agents/shared-workflows.md#bound-target-and-required-retirement).
At intake, before publication and final handoff validate exact live own PR/repository/default/base/head/remote
candidate and required delivery proof. Missing/conflicting identity holds the affected effect; never infer
acceptance, merge, deployment or cleanup from a historical checkpoint. Closed-unmerged is not delivered.

Keep live results in durable ignored receipts and the actual PR, not tracked delivery markers/tables, a persistent
pending-merge queue or recurring post-merge planning chore. Preserve historical acceptance/publication, including
TASK-00014's former mechanism, and canonical independent reports. A TASK `pr` is publication history, not live
merge proof. Human merge remains separate; preserve open-PR remote heads. Planning checks and `--write` stay
offline; routing does not query historical PRs or dispatch delivery.

Land also owns eligible local Git/Docker/storage retirement through `fight-project project-yii down TASK-NNNNN`. Verify
its exact publication and retirement outcome; preserve main, external storage, remote heads and base-owned
evidence. Resume only missing effects on the original installation. Do not add engine-wide checks, peer
reader scans, post-exit watchers or tracked updates to certify later success.

## Hierarchy and identities

| Level | Responsibility | Path and displayed ID |
| --- | --- | --- |
| EPIC | Destination, outcomes, and boundaries | `epics/00001-EPIC.md` · `EPIC-00001` |
| TICKET | Related use cases and requirements | `tickets/00001-TICKET.md` · `TICKET-00001` |
| TASK | Bounded implementation, normally one PR | `tasks/00001-TASK.md` · `TASK-00001` |
| SUBTASK | Temporary implementation coordination | Ignored `.runs/` material owned by a TASK |

Each level has an independent five-digit sequence. Inspect live and archived records before allocating IDs;
never reuse identities or close gaps by renumbering. Copy the owning `_…_TEMPLATE.md`; templates are not records.
ADRs remain `adr/NNNN-description.md`; focused instructions remain in `agents/`.

EPICs are approved before requirement decomposition; accepted TICKETs are decomposed into TASKs before execution.
Prefer vertical use cases, not layer-only assignments. State input, result/failure, side effects, validation,
permissions, and observable evidence; explicitly explain non-applicable concerns. Standalone bugs and chores may
have an empty `ticket` field and `kind: bug` or `kind: chore`; they do not need an invented product EPIC.

### Existing-record migration

The 2026-09-27 migration maps local `PRD-00001`/`PRD-00002` to `TICKET-00001`/`TICKET-00002` and local
`T-00001` through `T-00006` to `TASK-00001` through `TASK-00006`, preserving numbers, history, status, and blocker
edges. `legacy_id` records provenance. New EPIC parents summarize existing local outcomes, not imported planning.
Upstream Fight Common ticket/PRD identifiers and historical branch names remain unchanged. Wayfinder `WF-NNN`
decisions are not implementation TASKs. This is a rename, not an archive operation or re-verification of old work.

The 2026-09-28 reconciliation includes the later legacy `T-00007` merged in PR #8. It maps to
[TASK-00010](tasks/archive/00010-TASK.md), with `legacy_id: T-00007`, because TASK-00007 already identifies this migration
and TASK-00008/00009 were allocated. No existing TASK is renumbered. The imported record retains its complete
requirement text and maps every obligation to TASK-00008/00009. Under the maintainer's consolidation direction,
TASK-00010 is `wontfix` only as a duplicate delivery assignment, not as a rejection or completion of those obligations.
This documented collision mapping is an exception to numeric preservation, not permission to reuse an ID.

## Automatic parent completion

When a TASK becomes `done` or `wontfix`, complete eligible parent TICKETs and then EPICs in the same operation.
Count live and archived children. A live, non-terminal parent with at least one child closes when every child
is terminal: use `wontfix` if every child is `wontfix`, otherwise `done`. Parents without children or with an
unfinished child remain open. Preserve already-terminal and archived parents.

Child acceptance and intentional `wontfix` decisions remain with the child records. Parent completion requires
no separate assessment, independent review, QA, confirmation, or skill invocation. Record any remaining work as
an unfinished child rather than a separate parent-closeout gate. Parent status does not assert review, merge,
release, deployment or publication, and completion never archives records automatically.

Run `./bin/planning-check --write` during completion; it closes eligible parents and refreshes views.
Then run the read-only `./bin/planning-check`. Read-only validation never writes completion metadata.


## Metadata and lifecycle

```yaml
---
id: TASK-00007
ticket:
kind: chore
title: Migrate local planning to EPIC, TICKET, and TASK
status: in-progress
order: 1
blocked_by:
pr:
---
```

TICKETs require `epic: EPIC-NNNNN`. TASKs require `ticket: TICKET-NNNNN`, except standalone bugs/chores.
`kind` is `feature`, `bug`, or `chore`. `blocked_by` is a comma-separated list of TASK IDs. Preserve completed
edges; only unfinished blockers prevent execution. `order` is an optional positive priority number, lower first.
Unranked work sorts last; IDs break ties for deterministic display, not implicit priority. `pr` is an optional
full pull-request URL recording publication history, not live merge state. See [publication closeout](#publication-closeout).
Frontmatter uses flat, single-line values. Assign behavioral checks to the
[independent QA agent](agents/shared-workflows.md#qa-ownership). Reserve human action for decisions or external
operations outside QA's authority, not for running checks, returning evidence or waiving missing proof.

| Status | Meaning |
| --- | --- |
| `needs-triage` | Scope or ownership is not classified |
| `needs-info` | A decision or required evidence is missing |
| `ready-for-agent` | Decision-complete; executable when dependencies permit |
| `ready-for-human` | Human judgment or an external action is next |
| `in-progress` | Implementation or revision is underway |
| `done` | Acceptance and required verification are complete |
| `wontfix` | Intentionally closed without implementation |

Blocking is derived, never stored as a status. A terminal parent cannot have an unfinished child. `done` does not
assert independent review, merge, release, or deployment; record these separately. Apply [Automatic parent completion](#automatic-parent-completion)
in the operation that completes the final child.

## Board, indexes, and Roadmap

Edit the owning record. Run `./bin/planning-check --write` to refresh parents, indexes and the
[Board](tasks/BOARD.md), then `./bin/planning-check` to verify. The Board lists open TASKs by
status and priority. Keep strategy in the [Roadmap](ROADMAP.md) and history in the archive.
Archive only on request with `./bin/archive-planning`.

## Wayfinder

Maps investigate work too uncertain for approved implementation requirements. `wayfinder/README.md` indexes maps;
`wayfinder/tickets/WF-NNN-description.md` owns each decision and `wayfinder/research/` holds research evidence.
Use the local map and decision templates. Maps contain Active/Closed status, destination and done condition,
notes and linked decision summaries, decision table and dependencies, one Frontier, fog, and exclusions.
The map is an index, not a second store of decisions. Wayfinder tables and frontiers remain authored locally.

The Board names one unblocked Wayfinder review candidate only when an active map has a real decision frontier.
When none exists, say so. A Closed map has no frontier and links the resulting EPIC/TICKET/TASK handoff. A planning
handoff does not authorize runtime implementation; each executable TASK must have accepted scope.

## Map-wide planning order

Within one accepted map scope, finish decisions/grilling and all approved EPIC handoffs before decomposing its
EPICs into accepted TICKETs; finish that phase across the map before decomposing TICKETs into TASKs. Respect an
explicit narrower human choice without inventing dependencies between otherwise independent records/maps.
An interview-mode Wayfinder decision stays inside its own resolution boundary; it does not invoke EPIC-producing
`grill` automatically. Each grill writes at most one approved EPIC. Reuse settled decisions and live/archived IDs.

Use current map/Board/Roadmap handoffs and owning progress sections to distinguish decisions resolved, EPICs
written/approved, TICKET splits accepted and TASK splits accepted. Nonempty child tables and terminal parent
status are not phase markers. Missing/contradictory mapping needs the planning owner, not a history-wide search.
A Closed map may still have unfinished linked decomposition; continue that handoff without reopening decisions.
When phases are complete, recommend read-only `next` for Board-based selection; never start implementation.

## Execution evidence

For new runs resolve the canonical base through Git common-directory and registered-worktree metadata:

| Base-owned ignored path | Owner / purpose |
| --- | --- |
| `.runs/build/<TASK-ID>/` | Historical Build evidence when available |
| `.runs/reviews/<TASK-ID>/review.md` | Independent Reviewer only; canonical latest verdict, preserved history |
| `.runs/qa/<TASK-ID>/qa.md` | Independent QA only; canonical disposition, unique `runs/<run-id>/` evidence |
| `.runs/tasks/<TASK-ID>/runs/<run-id>/` | Work, checks, Land and other delivery evidence, including [detached build logs and exit files](../docs/engineering/LOCAL_TOOLING.md#record-a-detached-build) |
| `.runs/handoffs/<scope>/` | Cross-task or package handoffs; no duplicate of a TASK handoff |
| `.runs/prototypes/<scope>/` | Disposable design/prototype artifacts, never production code |
| `.runs/worktrees/` | Explicitly selected registered isolated worktrees, managed through Git |

This supersedes the old `.runs/<YYYY-MM-DD>-<slug>/` coordinate-build convention for **new runs only**. Preserve
historical and in-flight runs in place, including failed evidence; adoption grants no relocation/deletion authority.
Never stage `.runs/`. Keep application runtime and tool caches under Yii's `var/`, not provider scratch/cache paths.
Independent owners alone replace canonical reports; implementers/coordinators may read but never fabricate or
rewrite them. Unknown report/base ownership holds that action. Resume from the original TASK and Build run, even
after source removal; never choose the newest directory by name or silently allocate a replacement. See the
[shared binding](agents/shared-workflows.md) for identity, continuation and publication contracts and
[local tooling](../docs/engineering/LOCAL_TOOLING.md#inventory-old-evidence-without-moving-it) for inventory.
Existing explicit archive rules remain unchanged.

## Explicit-only archive operation

Archive only on an explicit request, never as a completion side effect. Inspect the owning command's dry run
before applying it; do not hand-move records into archives.

| Request | Command | Destination |
| --- | --- | --- |
| Archive TASKs | `./bin/archive-planning tasks TASK-00001 … [--apply]` | `tasks/archive/` |
| Archive TICKETs | `./bin/archive-planning tickets TICKET-00001 … [--apply]` | `tickets/archive/` |
| Archive EPICs | `./bin/archive-planning epics EPIC-00001 … [--apply]` | `epics/archive/` |
| Archive a map | `./bin/archive-planning wayfinder map-name [--apply]` | Existing Wayfinder archive directories |

TASKs must be terminal. TICKETs additionally require all child TASKs terminal; EPICs require all child TICKETs
terminal, including archived children. Maps must be Closed, all linked decisions Closed, their Frontier must say
`None.`, and their resolution must link an implementation handoff. The command repairs owned Markdown links and
refreshes generated views; ignored scratch and dependency files are not rewritten. Inspect the resulting diff,
authored continuity notes, and `./bin/planning-check` output. Never flatten or renumber archived history.

## Branches and completion

Use this checkout or an isolated worktree as explicitly chosen with the user. New TASK branches start at `develop`
as `feature/task-NNNNN-<slug>`; never commit directly to `develop` or `main`. Preserve existing authorized branches.
TASK PR titles use `TASK-NNNNN — <title>`. Coordination scratch belongs under gitignored `.runs/`, never planning.

Before a commit or PR:

1. Record verified TASK acceptance, outstanding evidence, and review status honestly; mark done only when verified.
2. Refresh Board/index/parent/Roadmap projections with `./bin/planning-check --write` and validate read-only.
3. Update authored parent progress and strategic narrative where the outcome changed; apply automatic parent completion.
4. Preserve dependency edges, and ensure their resolved status yields the correct execution frontier.
5. Refresh Wayfinder continuity and the advisory pointer when a decision or handoff changed.
6. Run `git diff --check` and the complete canonical `./bin/build`; inspect exit evidence, not timeout output.

No planning completion authorizes commits to protected branches, publication, release, runtime enrollment,
or automatic archiving. Project-owned package contracts and architecture remain authoritative.

Retired TASK numbers stay reserved. Allocate above TASK-00055 and any higher number already issued.
