# Principal and Authorization Mapping

**Labels:** `wayfinder:grilling`, `authorization`
**Mode:** HITL
**Status:** Closed
**Gate:** User binding approved for AccessControl v0.13.0
**Map:** [Yii AccessControl Starter Application](../../archive/maps/yii-access-control-application-map.md)
**Depends on:** WF-001, WF-003, WF-004, WF-005

## Question

How should package-owned User and Agent principals flow through Yii route and application authorization without
duplicating access-control policy in the framework layer?

## Must decide

- A request-scoped authenticated-principal abstraction that preserves the distinction between human User and Agent
  identities, authentication method, stable subject, current authority, and audit actor/subject.
- Mapping from JWT or signed Agent authentication into package-owned principal contracts without starter-owned
  shadow principal models or implicit conversion between User and Agent.
- Route-level coarse requirements versus application-level resource and direct-authority decisions; Actions express
  required intent and delegate decisions to public package contracts.
- Human roles/permissions, Agent permissions, direct authority operations, managed-policy constraints, ownership,
  and any organization/resource scope discovered in WF-001.
- Denial semantics, absent/deleted/disabled principals, stale grants, confused-deputy prevention, authority snapshots,
  and audit evidence for both allowed and denied sensitive operations.
- DI bindings and middleware/application seams that remain Yii-owned while policy remains package-owned.

## Released User resolver: support gap

The earlier v1.0.0 hold is lifted. [AccessControl v0.13.0](https://github.com/johnnickell/fight-access-control/tree/af3d08573fd7f1e3c6347c667d1df8c0023b729f)
includes the protected Permission fix from TASK-00209 and removes the resolver's `@internal` annotation.
[TASK-00051](../../../tasks/archive/00051-TASK.md) may update Composer and the lockfile together.

Create a fresh `CurrentPrincipalProvider` per User request. Inject Yii's trusted `AuthenticationContextProvider`
and AccessControl's `AuthoritativePrincipalResolver` at construction. Request code uses the provider.
Do not call `resolve()` directly, copy the resolver or calculate Role authority in Yii.

## Approved first-slice authority boundary

| Boundary | Yii responsibility | Package or application responsibility |
| --- | --- | --- |
| Human identity | Verify bearer claims under WF-005 and supply a trusted, request-owned `AuthenticationContextProvider`. Never accept a principal or grant list from the client. | Resolve the live User, session and complete Role-derived Permissions through a supported package provider. Reuse that snapshot only within the same request. |
| Route admission | Bind an explicit trusted declaration to each selected route and method; deny missing metadata. Keep authentication exceptions narrowly assigned by WF-005. | Check exact named Permissions through released authority contracts, not UI state, role labels or duplicate Yii policy. |
| Target and commit | Pass the trusted actor and requested target into the application; connect repositories and audit through WF-004's transaction boundary. | Enforce self/admin and target distinctions, managed-role and grant-tier rules, and recheck live authority at mutation time under the write fence. A route grant is not a target grant. |
| Refusal and audit | Preserve pinned safe `401`/`403`/`404` and conflict semantics; do not disclose lookups, internal failures or restricted evidence. | Known missing or stale identity is authentication refusal; unavailable or inconsistent authority is an operational fault, not an anonymous request or empty Permission set. Attribute audit to the trusted actor, distinct from the subject, under the owning use case. |
| Agent | No Agent/HMAC or Agent-to-User conversion in the first slice. | A later decision must use the separate signed request and direct Permission contract, never human session or Role authority. |

Trace two representative paths for acceptance: own-session read/revoke versus separately admitted admin revoke;
and custom Role or Permission changes when writer authority becomes stale. Include direct HTTP denial, no dispatch
or business write on refusal, transaction-time recheck after admission, and fresh ordered authority on the next
request. Verify an ordinary Role never grants a protected Permission, even with a managed Super Admin Role also
present, and authoritative read failures become safe server errors. Use the actual Yii web adapter and PostgreSQL,
not a client-only or trace-only demonstration. These checks describe implementation evidence.

## Acceptance evidence

- A principal matrix covering User and Agent authentication, authority lookup, route access, application decisions,
  denial responses, and audit attribution.
- Traced representative journeys proving no Action, middleware, repository, or client duplicates package policy.

## Resolution boundary

This ticket settles mapping and delegation boundaries. It does not invent policy, copy principal classes, make an
Agent a human session, expose internal coordinators, or implement middleware and authorization checks.
