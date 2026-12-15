---
id: TASK-NNNNN
ticket: TICKET-NNNNN
kind: feature
title: Bounded executable outcome
status: needs-triage
order:
blocked_by:
pr:
---

# Bounded executable outcome

## Outcome

State the independently reviewable vertical slice and its accepted requirement/decision authority.
For standalone bugs/chores use an empty ticket field and the appropriate kind.
Land owns [publication closeout](../CONVENTIONS.md#publication-closeout), exact live own-PR validation and
eligible local retirement. Keep publication history separate from live evidence; no persistent pending-merge
queue or recurring post-merge planning chore.

## Scope

- In scope:
- Out of scope:

## Acceptance Criteria

- [ ] Observable behavior or artifact, including rejection/failure evidence where applicable.

## Verification

List focused Work checks and the canonical `./bin/build`. For bugs, record a failing regression before repair or
explain why reproduction is infeasible. Validate tools directly, not with product tests or invalid fixtures.

For independent [QA](../agents/shared-workflows.md#qa-ownership), name the allowed setup, interface, actions,
expected results and refusals, and the evidence to keep. Name external prerequisites separately. Do not assign
testing or evidence collection to the operator.

## Completion Notes

Record actual results, warnings, omissions, and independent-review/PR state. No unverified done status.
