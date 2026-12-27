# Roadmap

## Current release priority

Resolve the protected User binding before switching the worker and Console in [TASK-00051](tasks/00051-TASK.md).

Use Common v2.1.0 and AccessControl v0.13.0 together in the [BootstrapSuperAdmin implementation](tasks/00051-TASK.md).
Symfony goes first. Each host tests its native command as it ships. A separate qualification TASK or a
cross-host evidence report is no longer required. Existing database and authorization boundaries still apply.

After bootstrap, [use the shared validation exporter](tasks/00056-TASK.md) for existing account forms.

Follow the [AccessControl feature sequence](https://github.com/johnnickell/fight-access-control/blob/develop/planning/epics/00022-EPIC.md)
one operation at a time through v1.0.0. Next come invitations and activation. Create work only for a real gap.

[Previous release plan and decisions](https://github.com/johnnickell/project-yii/blob/b3294a2a2c1d4650218c09f6efbc81a61d2df429/planning/ROADMAP.md)

### Yii product cutover order

Use the [current release priority](#current-release-priority).

## EPIC status

<!-- planning:epics -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | [EPIC-00003](epics/00003-EPIC.md) | Adopt Shared Standards and Current Stable Fight Packages | — | done | — | — |
| — | [EPIC-00001](epics/00001-EPIC.md) | Governed Yii Starter Foundation | — | done | — | — |
| — | [EPIC-00002](epics/00002-EPIC.md) | Maintained Yii Package Composition and Quality | — | done | — | — |
| — | [EPIC-00004](epics/00004-EPIC.md) | Production-Ready Yii AccessControl Starter — Human Accounts and Administration | — | ready-for-agent | — | — |
<!-- /planning:epics -->

## Current execution

<!-- planning:execution -->
| Route | TASK | Title | Status | Unresolved blockers |
| --- | --- | --- | --- | --- |
| Needs Info | [TASK-00051](tasks/00051-TASK.md) | Adopt atomic Super Admin bootstrap through Yii Console | needs-info | — |
| Waiting | [TASK-00056](tasks/00056-TASK.md) | Use Fight Common for Yii account input and form validation | ready-for-agent | [TASK-00051](tasks/00051-TASK.md) |

No TASK is currently executable; unresolved work may remain.
<!-- /planning:execution -->

## Planning Frontier

<!-- planning:frontier -->
None.
<!-- /planning:frontier -->

## Completed / Released

The governed Yii Starter Foundation is complete. Historical TASK-00002 records verified bounded Yii Fight Common
1.2 candidate composition, production graph, fail-closed deployment credentials, and canonical repair build.
Certification fixed JWT to HS256 and kept Yii Mail/Session unselected while retaining Symfony Mailer.
TASK-00005 established exact coverage and the non-root FPM gate; TASK-00006 recertified the rewritten candidate.
These are historical completion facts, not claims that the current lock already contains stable releases.
TASK-00007 completed reconciliation of the later legacy plan without discarding its work; the fresh canonical
gate passed. Fresh independent review accepted the reconciled head `97bf944` against `6aa5539`; landing records
publication separately from human approval or merge. At that historical checkpoint, stable adoption in TASK-00008
and the consolidated gate in TASK-00009 were unimplemented. The approved 2026-10-24 amendment adds shared-convention
implementation in TASK-00012 and raises the target stable versions without rewriting those historical completion
facts; the current handoff above records subsequent progress.
TASK-00010's duplicate closeout is not implementation evidence.
