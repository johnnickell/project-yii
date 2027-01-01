---
id: TICKET-00001
epic: EPIC-00001
legacy_id: PRD-00001
title: Yii Starter Product and Walking-Slice Acceptance
status: done
---

# Yii Starter Product and Walking-Slice Acceptance

## Problem Statement

A new Yii starter project needs governed boundaries: configuration-provider composition, DI bindings, HTTP and console entry points, Twig presentation, and future adapters. Fight Common and Fight AccessControl must remain public Composer packages only.

## Solution

The bootstrap establishes a governed hello-world foundation with Docker-backed tooling, a canonical `./bin/build` gate, hosted CI, and public-source guidance.

## Implementation Decisions

- Repository-local planning, architecture, triage, and public-source guidance are canonical.
- Docker-backed Composer, PHPUnit, lifecycle, and Yii-native console wrappers exist.
- `./bin/build` is the single noninteractive local and hosted gate.
- MIT, contribution, and security policies are present.

## Testing Decisions

- `./bin/build` validates the public Composer boundary and the Yii DI-backed hello-world seam.
- Hosted CI invokes the exact same `./bin/build` command.

## Out of Scope

- Login, persistence, browser journeys, releases, tags, Packagist publication, template enablement, create-project distribution.

## Further Notes

Migrated from PRD-00001; the completed foundation evidence remains unchanged.

## TASKs

<!-- planning:children -->
| Order | ID | Title | Parent | Status | Blocked by | PR |
| --- | --- | --- | --- | --- | --- | --- |
| — | [TASK-00001](../../tasks/archive/00001-TASK.md) | Establish the Governed Yii Starter Foundation | [TICKET-00001 — Yii Starter Product and Walking-Slice Acceptance](00001-TICKET.md) | done | — | — |
<!-- /planning:children -->