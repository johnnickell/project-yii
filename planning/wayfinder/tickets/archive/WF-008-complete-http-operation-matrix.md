# Complete HTTP Operation Matrix

**Labels:** `wayfinder:grilling`, `api`
**Mode:** HITL
**Status:** Closed
**Gate:** Owner accepted the reconciled 36-operation boundary and non-HTTP dispositions; Yii verification carries forward
**Map:** [Yii AccessControl Starter Application](../../archive/maps/yii-access-control-application-map.md)
**Depends on:** WF-001, WF-003, WF-005, WF-006, WF-007

## Question

Which released consumer capabilities are exposed over HTTP, and how does Yii prove exact operation-by-operation
compatibility with Symfony while documenting intentional CLI, worker, and composition-only exclusions?

## Accepted first-slice HTTP boundary

Adopt the [existing 36-operation matrix](https://github.com/johnnickell/project-symfony/blob/b3022557c9b95521fd7df50d69c489f424a901d4/planning/wayfinder/research/WF-008-http-operation-matrix.md)
by reference. It gives each method, `/api/v1` path, operation ID, permission, use case, and declared status set;
[WF-003's accepted private OpenAPI artifact](WF-003-yii-adr-and-shared-openapi-contract.md#accepted-symfony-evidence)
is the request, response and status baseline. The artifact's SHA-256 was verified as
`3404c344ae8fd70a0d8f8eabffbe095b330031da824dc8acd5b31a6b6cca4e29`. A read-only comparison matched all
36 operation IDs, methods, paths and declared status sets (31 paths). This checks the two records agree; it does
not qualify every live response or Yii implementation. No new Symfony work is required.

| Matrix family | Operations | Yii scope |
| --- | ---: | --- |
| Authentication and self-service | 14 | CSRF, form schemas, `/me`, sign-in, activation, refresh/logout, password change and recovery, and own/admin session list and single-session revocation. |
| Invitations and Users | 12 | Invitation issue/status, correction of a **pending invitation's** address, resend/retry, User list/detail, disable/enable/restore and User–Role changes. No account email change or User deletion. |
| Roles and Permissions | 10 | Role list/detail/create/rename/remove, Role–Permission reads and changes, Permission list/detail. No Permission-definition writes or generic policy editor. |

### Yii-owned behavior and verification

- Apply [WF-005 auth and session decisions](WF-005-authentication-and-account-security.md) and
  [WF-006 live authority and write-time checks](WF-006-principal-and-authorization-mapping.md). The reference
  matrix's later Symfony firewall and client retry wording do not override Yii's accepted rules. Keep role
  revisions and safe `409` conflicts; do not retry a stale business write automatically.
- Keep search disabled (including URL-supplied terms) and preserve the agreed table sort, pagination and URL
  behavior. An invitation success means the documented account/assignment outcome, not mail receipt; preserve
  separate commits and don't blindly retry uncertain writes. Keep first-admin bootstrap on the CLI.
- [WF-007](WF-007-messenger-scheduling-and-mercure-contract.md) adds `rtt` only inside an issued access JWT and
  publishes approved events after commit. It adds no account API route. Mercure, HTML fallback, static assets and
  operational routes are not account operations.
- Yii implementation owns the Action/Responder names, package dispatch, transaction and audit bindings, and
  client journeys by operation ID. Verify its private OpenAPI export against the baseline and check actual wire
  outcomes, including exact admission, target denials, stale writes, refresh conflicts, and safe errors. Keep
  any accepted Yii difference explicit; do not duplicate the reference schemas into this planning record.

### Package capabilities outside the account API

Use [WF-001's AccessControl inventory](../../research/wf-001-released-package-contract-audit.md#accesscontrol-capabilities)
and [Common inventory](../../research/wf-001-released-package-contract-audit.md#common-capabilities) for concrete
symbols and documentation. A released capability alone does not add a route.

| WF-001 families | First-slice disposition |
| --- | --- |
| AC01–AC03, AC06–AC08 | HTTP only where listed in the 36-operation matrix. No account email-change lifecycle, User delete, bulk session revoke, direct User permission writer or extra catalog/profile endpoints. |
| AC04, AC17–AC18 | Composition: current principal, persistence, transactional audit, internal event handling and schema composition. `/me` is the safe existing projection, not a raw authority API. |
| AC05 | Worker: committed invitation/reset discovery, delivery, retry and expiry under WF-007. Only the specific invitation status row is HTTP. No worker or delivery operations feed. |
| AC09 | Managed-policy preview/apply is CLI under WF-004; definitions and planning are composition, not HTTP. |
| AC10–AC14 | Agent/HMAC, Agent MCP and credential workflows are outside this slice. No public registration or registration recovery. |
| AC15–AC16 | Feature provisioning/preparation belongs to operator CLI if selected later; feature availability is composition. Feature administration is outside this HTTP slice. |
| Common C01–C20, X01–X03 | Keep the inventory's composition, worker, development CLI, optional and unsupported dispositions; none adds an account API operation. |

Document CLI/worker behavior in the implementation's operator guidance and deliberate exclusions in developer/API
scope guidance. Do not add screens for non-HTTP capabilities.

## Resolution

The owner confirmed the 36 existing operations as the complete first-slice HTTP boundary and accepted the
non-HTTP dispositions above. Yii runtime verification remains implementation work. The next planning decision
is [WF-009 — Published React Foundation Adoption and Full API Console](WF-009-symfony-client-adoption-and-full-api-console.md).

## Resolution boundary

This ticket accounts for the full public consumer surface; it does not require one endpoint per class, expose package
internals, override Symfony's wire authority, invent UI-only behavior, or implement operations.
