# Yii ADR and Shared OpenAPI Contract

**Labels:** `wayfinder:prototype`
**Mode:** HITL
**Status:** Closed
**Gate:** Satisfied for the first slice; owner accepted the two-operation transport and private export proofs
**Map:** [Yii AccessControl Starter Application](../../archive/maps/yii-access-control-application-map.md)
**Depends on:** WF-001, WF-002

## Question

How will Yii implement a versioned Action-Domain-Responder API while remaining exactly wire-compatible with the
Symfony starter's canonical client-facing wire contract?

## Must decide

- Prototype an invokable Yii Action resolved through DI, a project-owned Responder, route registration, request
  parsing and validation, domain command/query invocation, and PSR-7 response production through the real stack.
- Define the Action/Responder responsibility split so Actions translate transport input, application services
  produce authoritative results synchronously, and Responders alone translate outcomes to wire responses.
- Adopt Symfony's exact version prefix, paths, methods, operation IDs, parameters, schemas, status codes, JSend
  success/fail/error envelopes, validation failures, domain failures, and unexpected-error semantics.
- Decide content negotiation, JSON media type, pagination/filter conventions, correlation metadata, idempotency
  inputs where required, and stable error identifiers without leaking internal exception or coordinator types.
- Generate exactly one Yii-owned OpenAPI 3.1 document in one pass by scanning installed Fight AccessControl
  `openapi/` schemas (explicit `openapi/bootstrap.php`, as verified by [WF-001](../../research/wf-001-released-package-contract-audit.md))
  plus Yii Actions, request/response DTOs, routes, security declarations, and local
  components; do not copy Symfony's complete artifact or merge independently generated specifications.
- Own the generator command, private export, drift check, servers, tags, paths, operations, security schemes,
  status codes, and Yii-specific errors while comparing normalized client-facing semantics with Symfony. Defer a
  checked-in artifact or Swagger UI until a named consumer needs it and the map owner approves it.
- Record how Yii-native Actions and routing are used without importing Symfony controllers or framework adapters.

## Accepted Symfony evidence

The accepted Symfony human-account and administration contract was verified in the local runtime. The reference is
[`johnnickell/project-symfony` at `29ec802d2998ce5dfd37082ec2d8738012cbd6d7`](https://github.com/johnnickell/project-symfony/tree/29ec802d2998ce5dfd37082ec2d8738012cbd6d7),
Symfony TASK-00009, [PR #40](https://github.com/johnnickell/project-symfony/pull/40). Independent Review accepted that
revision and explicitly retained the Engineer-19 private OpenAPI/CSP evidence. Independent QA passed 15 scenarios
(4 fresh reconciliation/delivery checks, 11 reused product scenarios; 0 failed or incomplete). The canonical local
reports are `.runs/reviews/TASK-00009/review.md` and `.runs/qa/TASK-00009/qa.md` in `project-symfony`.

- **Artifact:** `project-symfony/.runs/tasks/TASK-00009/runs/run-aNtPOoI5-engineer-19/openapi.json`, SHA-256
  `3404c344ae8fd70a0d8f8eabffbe095b330031da824dc8acd5b31a6b6cca4e29`. The local
  `var/reports/account-openapi.json` matched byte for byte at inspection; use the digest, not that mutable path,
  to identify the snapshot. Neither JSON file is tracked or exposed as an HTTP endpoint.
- **Reproduction inputs:** `scripts/account-openapi.php`, `scripts/account-openapi-contract.php`,
  `config/routes.php` and `composer.lock` at the accepted revision matched the retained run's source hashes.
  The reviewed run produced 36 operations at 31 paths against the actual local route collection; repeat export
  was byte-identical. Live HTTPS checked all five public form metadata responses and the CSRF response. This is
  not a live response-by-response check of all 36 operations or acceptance of a newer Symfony head.
- **Other verification:** The exact-revision build passed (Unit 335 tests / 1,369 assertions, 2,447/2,447 owned
  statements; Integration 4 / 14; Functional 5 / 27). Persisted browser/MySQL journeys, captured local mail,
  session revocation and safe audit omission, permissions, and bounded catalogs/history were qualified by
  Review and QA. The reports do not prove all browsers, production behavior, or a Yii pass.

Use this as the comparison baseline for the first human-account slice, not as a complete starter-wide wire
contract. Match `/api/v1` methods, operation IDs, JSON inputs/results and safe JSend statuses
for authentication, invitations, Users, Sessions, Roles and Permissions. Match generic reset acknowledgments,
missing Role 404 and stale Role 409 with authoritative refetch and no automatic retry. Match short-lived in-memory
bearer and CSRF proof, host-only Secure/HttpOnly/SameSite=Strict cookies scoped to `/api/v1/auth`, exact Origin,
Fetch Metadata when present, and refresh rotation, expiry and revocation. Keep server-side permission, target,
current-session, managed-role and grant-tier checks independent of the UI. Verify rejected writes leave state
unchanged. Preserve local capture and invitation-led CLI bootstrap, including recovery after post-commit failure.

For the catalogs, match bounded `page`/`per_page`, `sort`/`order`, totals over the same authorized query and
whole-dataset sorting with ascending ID ties. Users allow `ID` and `Created`; Roles and Permissions also allow
`Name`. Keep search disabled, including URL-supplied text. Verify copied URLs, reload and Back/Forward restore
supported state without loops or stale results and preserve unrelated host URL parameters.

Yii should own native routing, DI, request admission, Actions/Responders, persistence and transaction composition,
branding and local tooling. Compare behavior, not Symfony classes, cookie names, database layout or build wrappers.
Use the retained JSON as input to comparison, not as Yii's generated OpenAPI document. Agent OS
[TASK-00602](https://github.com/johnnickell/fight-agent-os/blob/develop/planning/tasks/00602-TASK.md) and
[TICKET-00144](https://github.com/johnnickell/fight-agent-os/blob/develop/planning/tickets/00144-TICKET.md) inform
scope only. Agent/HMAC, account email change, production mail and deployment are out of the first slice;
invite-address correction before activation is a separate, already shipped operation.

**Approved:** Use this digest-pinned Symfony export as the behavioral baseline for the first Yii human-account
and administration slice. The product goal is production readiness; Symfony's local HTTPS, persisted data, and
captured-mail checks prove the tested behavior, not production readiness. Production mail and deployment are
outside this slice. The wider map still needs a Symfony-owner-accepted versioned contract for operations outside
this export, with revision, artifact path and acceptance reference. This approval
does not close WF-003, authorize implementation, change the package baseline or advance WF-009.

## Yii proof plan

**Question:** Can Yii's actual HTTP stack implement the approved wire contract without moving transport concerns
into application services or importing Symfony adapters?

Use one custom role and two operations from the pinned OpenAPI export: `GET /api/v1/roles/{roleId}`
(`account_read_roles`) and `PATCH /api/v1/roles/{roleId}` (`account_role_rename`). Rename exercises parsed JSON
(`name`, `expected_revision`), validation and a real wire-level conflict without needing account setup or mail.

- Use the [configured HTTP factory](../../../../src/Adapter/Bootstrap/ConfiguredApplicationFactory.php), Yii DI,
  native routing and the PSR-15 middleware stack. Send PSR-7 requests through the application, not directly to
  an Action. Resolve invokable Actions through DI; keep parsing and validation at the transport boundary, outcome
  selection in the command/query collaborators, and wire mapping in Yii's Responder and safe error boundary.
  Use deterministic in-memory role state and a synthetic admitted principal as fixtures. Neither proves real
  persistence, concurrency, sessions or request admission; those belong to later decisions.
- Compare read and rename `200` responses, then read back the updated name and revision. Check submitted field
  validation (`400`), missing role (`404`) and stale revision (`409`, JSend `fail` with `State conflict.`).
  Read back unchanged state after rejected writes. Check malformed JSON and an unexpected failure separately:
  the existing [Yii HTTP journey](../../../../tests/Integration/HttpApplicationJourneyTest.php) expects `500` with
  `Syntax error` for malformed JSON and exposes the thrown message for an unexpected failure. Treat both as
  baseline observations, not behavior to preserve. Show a safe malformed-input response and a redacted `500`,
  using Symfony's observed response where available; label any case inferred only from the document.
- Record the Yii revision and Symfony artifact digest. Compare method, path, operation ID, parameters, body,
  response schemas, media type and required headers for the two operations. Normalize only non-behavioral
  differences such as key order, document metadata and equivalent references; record every wire mismatch.
  Try the two-operation, single-pass OpenAPI 3.1 export using installed schema carriers and Yii declarations
  if the tools and matching schemas are already available. If they are not, record the exact missing tool or
  schema; don't install a dependency, copy the Symfony document or claim generation passed. Decide repository
  artifact and Swagger UI policy separately within WF-003 after evidence, not as prototype prerequisites.
- Keep the runnable proof, reproduction command and sanitized comparison under `.runs/prototypes/wf-003/`.
  Do not alter tracked runtime configuration, add production endpoints or start a worktree. Return findings to
  WF-003; a passing transport example alone does not close the decision or establish production readiness.

## Yii proof result and accepted resolution

The disposable proof at `.runs/prototypes/wf-003/README.md` passed nine checks against the pinned Symfony export
using Yii revision `7378a1935be03fbf5ae85cba2b5c99b42bf4d0c9`. Native routes and DI resolved both invokable
Actions; the read, rename and readback matched the tested schema, and rejected writes left fixture state unchanged.
Yii's current error middleware emitted raw diagnostic text in a `500` for both malformed JSON and an unexpected
failure. The scratch account boundary distinguished parser errors from downstream failures and used Fight Common's
public `SafeJSendErrorMiddleware` for a safe `400`, `404`, exact stale-role `409`, and redacted `500`. Keep the
account API boundary explicit; do not copy the probe into production or change the HTML route's policy by inference.
This was an in-process proof with in-memory state and no real admissions, persistence, HTTPS or production check.

The initial transport proof did not generate a Yii document. Comparing the pinned export's six released schema names to installed declarations
found two missing in AccessControl 0.8.0: `Fight.AccessControl.RoleName` and `Fight.AccessControl.PermissionName`.
Symfony's installed AccessControl 0.11.0 (`6258682512e2c8d76a3fa655dd633167bd8f55b6`) declares all six and
requires Common `^1.5.1`; the accepted Symfony lock resolved Common 1.5.1
(`c73690164a9f112dbf14d774c56a7c01519b88aa`) and dev-only `zircote/swagger-php` 6.11.0. Yii's Common `^1.4`
constraint admits 1.5.1 but is locked at 1.4.0; AccessControl `^0.8` does not admit 0.11.0. No generator is installed
in Yii. Package identity and schema declarations are evidence, not a Yii compatibility result.

**Approved for now:** Qualify AccessControl 0.11.0, Common 1.5.1, and dev-only `zircote/swagger-php` 6.11.0 for
this slice. These are exact proof inputs, not a permanent dependency policy or a replacement of the WF-001 baseline.
Keep a satisfying Common constraint. Generate one private Yii-owned OpenAPI 3.1 export in a single pass from
native route and transport declarations plus the installed package's schema carriers. Start with the same two
operations and check repeatability, reference resolution, and agreement with the pinned contract and actual Yii
responses. Keep generated JSON out of Git; defer Swagger UI unless an approved consumer needs it.

Recheck stable release availability before dependency selection for implementation. Common 2.0 and AccessControl
1.0 are expected; neither is approved or qualified here. If either is proposed, review the released compatibility
and migration notes, public contracts, and schema changes, including compatibility of the pair. Requalify the
changed behavior and OpenAPI comparison against the pinned Symfony reference, and ask the map owner before
substituting versions. A planned release, dev alias, or passing proof on another version is not evidence.

The owner separately approved preparing proof dependencies in disposable scratch. The follow-up at
`.runs/prototypes/wf-003/openapi-proof/README.md` verified the three installed package identities and generated a
private Yii OpenAPI 3.1 document from the same two Yii routes and the installed carriers in one scan. Two exports
were byte-identical (SHA-256 `2b9cece15effee39e2850c1c8ee459b072a4fc662f5b1193ab79c3f289d76cb7`). Both
operations' structured wire metadata, bearer scheme, and resolved schemas matched the pinned Symfony export.
All nine Yii fixture response checks passed against the generated document. Prose was not compared mechanically;
no live Symfony or request admission recheck ran. Composer reported 25 advisories in seven scratch dependencies;
no advisory triage, root dependency change, or production qualification was performed.

**Accepted resolution:** Use Yii's native routes, DI, invokable Actions and project
Responders, with explicit safe error handling for the account API. Generate and check one private document from
Yii-owned route and transport declarations and the installed public schema carriers. Use the pinned Symfony
contract for documented JSON media, parameters, pagination, headers, and errors; do not add public correlation
or idempotency fields without a documented operation requirement. Require the future drift check to catch route,
operation ID, schema and documented response mismatches and pair it with selected actual-response tests. The
proof justifies this design for the first slice, not all 36 operations, database/authentication design, a new
package baseline, or a production-readiness claim. The map owner accepted this resolution and approved closing
WF-003. This does not authorize production implementation or changes to any dependency.

## Resolution boundary

This ticket may settle Yii's internal HTTP adapter pattern and adoption mechanics. It cannot redefine Symfony-led
wire semantics, invent operations before the operation matrix, expose package internals, or implement the API.
