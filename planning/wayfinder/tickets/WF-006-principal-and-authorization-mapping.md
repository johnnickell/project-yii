# Principal and Authorization Mapping

**Labels:** `wayfinder:grilling`, `authorization`
**Mode:** HITL
**Status:** Closed
**Gate:** Planning accepted; stable adoption still waits for published and verified AccessControl v1.0.0
**Map:** [Yii AccessControl Starter Application](../yii-access-control-application-map.md)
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

AccessControl [0.11.0](https://github.com/johnnickell/fight-access-control/tree/6258682512e2c8d76a3fa655dd633167bd8f55b6)
is the provisional first-slice proof version. Its [README](https://github.com/johnnickell/fight-access-control/blob/6258682512e2c8d76a3fa655dd633167bd8f55b6/README.md#L98)
and HTTP admission guide tell consumers to compose a fresh `CurrentPrincipalProvider` with a trusted
`AuthenticationContextProvider` and `AuthoritativePrincipalResolver`. The provider constructor requires that concrete
resolver, but the resolver is marked `@internal`. The same annotation remains in the newer released 0.11.1
(`2fd910c7d77be645f1f33b45cb2ebc265a89ffa3`). No supported alternate factory or owner clarification was found
in the inspected release and current authority guidance. The guide explains how the wiring works, not which part
is a stable consumer contract.

[Accepted Symfony TASK-00009](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/config/account.php#L238)
and Fight Agent OS bind the resolver during composition and call the provider from request code. That demonstrates
working consumer wiring, not permission for Yii to rely on `@internal` or call `resolve()` directly. No copied
resolver, shadow User principal or starter-owned role calculation is an acceptable fallback.

There is also a release qualification gap: AccessControl [TASK-00209 / PR #301](https://github.com/johnnickell/fight-access-control/pull/301)
accepted stricter checks that verify which Role grants protected Permissions, including when repository reads
are inconsistent. The accepted fix `5e12446baed48ab5ad835cd5d9f7b874fc36775b` is absent from the 0.11.0 and
0.11.1 release ancestry; the 0.11.1 resolver source still predates those checks. Registry metadata identified
0.11.1 as the newest stable at inspection. Accepted upstream work is not a published consumer fix. Do not qualify
protected User authority on either archive by inferring that a passing older Symfony journey covers this case.

**Approved development binding:** Use the same existing wiring as Symfony and Fight Agent OS. Yii creates a fresh
`CurrentPrincipalProvider` for every request with its trusted `AuthenticationContextProvider` and injects the
package's `AuthoritativePrincipalResolver` at construction only. Request code calls the provider, not the resolver.
Do not copy the resolver, add a shadow principal or add Agent/HMAC to the first slice. This is explicit approval for
provisional development wiring, not a claim that the published 0.11.x annotations changed.

**Stable dependency hold:** The owner identified AccessControl **v1.0.0** as the first planned stable release
containing TASK-00209. The sequence is the Fight Common **v2.0.0** tag, its integration into AccessControl
`develop`, then the AccessControl v1.0.0 release. AccessControl **TASK-00247** tracks making the existing constructor
wiring explicitly public for that release. Neither 0.11.0 nor 0.11.1 includes the protected Permission fix. Proceed
with authorized Yii development using the existing wiring, but wait for the published v1.0.0 tag and verify its
package identity, public binding and fix before treating protected Permission checks as a stable dependency. The
planned release is not a permission to change Yii's lockfile or substitute an unpublished build.

[TASK-00003](../../tasks/00003-TASK.md) inspected a newer published pre-v1 release, AccessControl v0.13.0.
Its ancestry includes TASK-00209 and its resolver class no longer carries `@internal`. This updates the earlier
0.11.x source comparison; it does not replace the v1.0.0 requirement or qualify stable protected User behavior.
Yii's existing lock and provisional binding remain unchanged.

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
not a client-only or trace-only demonstration. The owner approved these boundaries; the described checks remain
implementation evidence, and the stable dependency hold remains in force. The map owner approved closing WF-006
as a planning decision without waiving that hold.

## Acceptance evidence

- A principal matrix covering User and Agent authentication, authority lookup, route access, application decisions,
  denial responses, and audit attribution.
- Traced representative journeys proving no Action, middleware, repository, or client duplicates package policy.

## Resolution boundary

This ticket settles mapping and delegation boundaries. It does not invent policy, copy principal classes, make an
Agent a human session, expose internal coordinators, or implement middleware and authorization checks.
