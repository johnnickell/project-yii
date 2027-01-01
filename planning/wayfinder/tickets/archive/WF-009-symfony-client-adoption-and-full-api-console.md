# Published React Foundation Adoption and Full API Console

**Labels:** `wayfinder:grilling`, `frontend`
**Mode:** HITL
**Status:** Closed
**Gate:** Yii host, screen coverage and build-only asset policy accepted; browser and build verification carry forward
**Map:** [Yii AccessControl Starter Application](../../archive/maps/yii-access-control-application-map.md)
**Depends on:** WF-003, WF-005, WF-007, WF-008

## Question

How will Yii use the published React Foundation package for its administration console while owning its HTML shell,
routing, and browser session composition?

## Adoption direction

Consume the exact published [`@fight-systems/react-foundation@0.1.0`](https://www.npmjs.com/package/@fight-systems/react-foundation/v/0.1.0)
through its public `/account`, `/controls`, and `/styles.css` exports. Supersede the Symfony client source-copy
plan: no copied source, package fork, deep import, or local tarball substitute. Record the resolved version and
integrity in the eventual Yii lockfile. [Agent OS release verification](https://github.com/johnnickell/fight-agent-os/blob/dd8e536a194fada120dda6427071b2fa0c039c9c/planning/tasks/00599-TASK.md#published-release-and-independent-verification)
is supplier evidence, not proof of a Yii install.

## Accepted behavior reference (not the installed Yii dependency)

Use [Symfony TASK-00009 / PR #40](https://github.com/johnnickell/project-symfony/pull/40) at
[`29ec802d2998ce5dfd37082ec2d8738012cbd6d7`](https://github.com/johnnickell/project-symfony/tree/29ec802d2998ce5dfd37082ec2d8738012cbd6d7)
for observable account, administration, session, and table behavior, alongside the [WF-008 API matrix](WF-008-complete-http-operation-matrix.md).
The exact local Review accepted that revision and QA passed 15 scenarios. The reviewed host was `assets/app.tsx`;
its retained `@fight/react@0.1.0` archive had SHA-256
`9ee539b749f173dc03b7551a4d77688f92003aad6f587a546d0cd923b599f975`. It was **not** the published Yii dependency.
The independently verified npm archive (`@fight-systems/react-foundation@0.1.0`, SHA-256
`65e62e098848107b052e0b966cba914dee06ed1e5c009f481468a2eef9ca0f9f`) supplies the public API and exact lockfile
integrity reference. Neither record qualifies Yii's host, routing, SSE wiring or integration. No newer Symfony work
is needed for this planning decision.

## Yii routing and session requirements

- Yii owns a bounded HTML catch-all for known React page paths or explicitly reserved page namespaces. Admit
  only HTML document requests using `GET` or `HEAD` within that boundary, after explicit server routes have
  precedence. Do not turn unmatched paths throughout the application into successful HTML responses.
- Exclude API, asset, and operational paths even when the request accepts HTML. Preserve their usual error
  envelopes, status codes, and method handling, including JSON errors on missing API routes, missing-asset
  responses, and `405` with `Allow` where required. The fallback must not intercept a wrong-method request.
- Yii owns the in-page React router and history. Keep one account session owner for the running app, above
  route changes. Pass its services to screens, including sign-in where it participates in the shared session;
  do not mount a second owner there or recreate it on route changes. Keep the accepted in-memory access token
  and HttpOnly refresh-cookie behavior; never persist browser credentials or cached authority. The server still
  authorizes protected requests.

## Accepted Yii host and coverage

- Keep editable React/TypeScript, host styles, build config and the npm lockfile in `client/`. Generate
  `public/dist/` assets and the manifest with an explicit client command such as `./bin/client build`.
  Do not commit the output or generate it during `./bin/build`, routine CI or tests, or stack startup.
  Twig resolves assets from the explicit client build. Import the published compiled stylesheet once, then
  Yii's own overrides; shared styles do not require a Sass build. Production serves built files, not a Node
  development server.
- Use the package's public screens and account services for its account operations. Create the account session
  once at the Yii host boundary and use `LoginPage` with that owner, not a standalone `LoginJourney` that creates
  another one. Keep credential-link pages inert until explicit submission. Use Yii's private one-pass OpenAPI
  output for Yii-owned API types and bindings; do not replace package clients with duplicate host clients.
- Yii owns navigation and permission-based affordances, accessible layouts, view states, confirmation and
  authoritative refresh. Follow [WF-007](WF-007-messenger-scheduling-and-mercure-contract.md#accepted-subscription-contract)
  for SSE ownership, grant renewal and API refetch. The inspected release guide and source do not establish a
  public SSE integration. Verify that wiring via the public API during implementation; don't add a second session
  owner, deep import, or assume the package implements `rtt`.

| Screen or host service | WF-008 operations supported (use the matrix for exact operation IDs) |
| --- | --- |
| Shared session, sign-in and public account forms | CSRF, form schema, `/me`, login, refresh, logout, activation, reset request and completion. |
| Account security and User session panel | Password change, own and other-user session lists, single-session revocation for each with its own permission and admin reason where required. |
| Invitations and Users | Issue, status, correct a pending invitation, resend and retry; User list/detail, disable/enable/restore and Role assign/remove. |
| Roles and Permissions | Role list/detail/create/rename/remove, membership read/grant/revoke, Permission list/detail. |

These groups account for the 36 operations without requiring a separate screen per operation. Document CLI,
worker and composition-only behavior instead of adding console screens for it.

## Acceptance evidence

- Show that the pinned npm package resolves through its public exports in the explicit client build and that
  the branded Yii shell, backend, and browser journeys work together. Prepare assets separately before focused
  browser acceptance; the test runner does not generate them. Use the screen-to-operation matrix to scope
  focused browser and component checks.
- In a real browser, observe the document identity or document requests. Internal links and same-app Back/Forward
  must not reload the HTML document or remount the session owner. Opening a copied deep link and explicitly
  reloading must each boot the requested screen directly with one document load and no extra reload or redirect
  loop. Verify both public and admitted protected routes and preserve approved sign-in return behavior.
- For Users, Roles, and Permissions, prove copied table URLs, explicit reload, and Back/Forward restore supported
  page, size and sort without duplicate reads, stale rows or history loops. Preserve unrelated URL parameters;
  keep Access Control search disabled even when a URL supplies search text.
- Probe the fallback with a valid deep link, an unknown path outside its boundary, missing API/asset/operational
  paths, and known routes with the wrong method. Include `Accept: text/html` on excluded paths and verify they
  never return the React shell in place of their normal responses.

## Resolution boundary

The owner accepted the Yii host, coverage for all 36 operations, and the build-only `public/dist/` policy.
Browser and build acceptance belong to implementation. This does not authorize a dependency install, router
implementation, API change, or changes to any later decision. Continue planning at
[WF-010 — Implementation Handoff Acceptance Contract](WF-010-implementation-handoff-acceptance-contract.md).
