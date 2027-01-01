# Authentication and Account Security

**Labels:** `wayfinder:grilling`, `security`
**Mode:** HITL
**Status:** Closed
**Gate:** First-slice authentication design and Yii request admission order accepted; implementation evidence carried forward
**Map:** [Yii AccessControl Starter Application](../../archive/maps/yii-access-control-application-map.md)
**Depends on:** WF-003, WF-004

## Question

How will Yii adopt Symfony-led JWT and refresh-session behavior while enforcing the same account-security contract
through Yii-owned middleware and composition?

## Must decide

- Exact access-token and refresh-session issuance, expiry, claims, signing/key rotation, validation, revocation,
  reuse detection, and session-family rotation semantics adopted from Symfony.
- The expected browser lifecycle: in-memory access token plus Secure, HttpOnly refresh cookie unless Symfony's
  active Wayfinder settles a safer compatible contract; define cookie scope, SameSite, expiry, and clearing.
- Yii PSR-15 middleware ordering for request-scoped authentication, principal attachment, authorization, validation,
  exception translation, correlation, CORS/origin checks, CSRF defenses, and response hardening.
- Login, refresh, logout, session revocation, invitation activation, password reset, password change, and the
  security effects of account lifecycle changes. Keep email change outside the first slice.
- Per-operation throttling and enumeration resistance, generic responses where required, credential/session rotation
  after sensitive changes, and audit/event requirements.
- How human grants are represented and exposed to Actions without embedding policy decisions in middleware or UI.
- Configuration validation and fail-closed behavior for keys, cookie security, trusted origins, clocks, and proxies.
- Rate-limit authentication and recovery by appropriate account/source dimensions and keep credentials, tokens,
  secrets, and raw sensitive request material out of logs.

## Symfony gate evidence and approved baseline

The first human-account slice has an immutable, accepted reference:
[`project-symfony@29ec802d2998ce5dfd37082ec2d8738012cbd6d7`](https://github.com/johnnickell/project-symfony/tree/29ec802d2998ce5dfd37082ec2d8738012cbd6d7),
TASK-00009 [PR #40](https://github.com/johnnickell/project-symfony/pull/40). Use the digest-pinned OpenAPI artifact
and evidence in [WF-003](WF-003-yii-adr-and-shared-openapi-contract.md#accepted-symfony-evidence). Symfony's canonical
Review and QA accept that subject; retained evidence includes live HTTPS CSRF bootstrap, origin and anonymous
admission, persisted session behavior, and a real admin revocation that caused the member's next refresh to
return `401` and the UI to return to sign-in. QA reused qualified product evidence on the exact accepted patch;
this is not a fresh replay of every auth case or Yii evidence.

- **Shipped:** `config/account.php`, `BearerAuthenticationContext`, and the released principal provider compose a
  15-minute access JWT and check current User/session/authority on protected requests. The released issuer emits
  `sub`, `sid`, `type`, `auth_version`, `iat`, and `exp`; roles and permissions are not token claims. Ordinary
  refresh sessions use 1-day idle and 2-day absolute limits; remembered sessions use 30 days idle and one year
  absolute. The reference also configures a five-second concurrent-conflict window. The map owner approved
  these settings for Yii as described below.
- **Shipped browser boundary:** `AccountCookies` and `CookieMutationAdmission` keep refresh and nonce cookies
  host-only, Secure, HttpOnly and SameSite=Strict under `/api/v1/auth`; exact Origin, Fetch Metadata when present,
  and nonce-bound `X-CSRF-Proof` govern the applicable cookie mutations. These routes reject Authorization rather
  than substituting bearer auth. `/me` and password change require bearer; CSRF bootstrap and allowlisted form
  metadata do not. Use the pinned document and exact route/source when choosing the method-and-route exceptions;
  do not exempt the whole auth prefix.
- **Preserve distinct outcomes:** `RefreshAction` returns fresh access data and a replacement cookie on success;
  a bounded concurrent loss returns `409` without tokens or cookie changes. Terminal replay/revocation is a
  sign-in-again outcome. The accepted action also clears cookies on unexpected refresh exceptions; that is a
  source observation, not evidence of revocation or rollback. Decide the wire/client behavior for uncertain state
  explicitly and reconcile with the contract owner if a change is needed. No automatic replay.
- **Only planned:** The later [Symfony WF-005 resolution](https://github.com/johnnickell/project-symfony/blob/ad5fdc4c0ef08bab69b0df6c236a6547b72f168f/planning/wayfinder/tickets/WF-005-authentication-account-security-contract.md#resolution)
  approves a wider firewall direction and extended JWT claims. Symfony [TASK-00018](https://github.com/johnnickell/project-symfony/blob/develop/planning/tasks/00018-TASK.md)
  is still unstarted and unauthorized in the inspected record. Do not treat Symfony Security, the proposed
  `iss`/`aud`/`jti`/`nbf` profile, or Symfony's planned Mercure token as shipped in that baseline. Yii's
  realtime token is a separate [WF-007 decision](WF-007-messenger-scheduling-and-mercure-contract.md#accepted-subscription-contract).

**Approved:** Use the accepted, shipped TASK-00009 human-account slice as WF-005's external baseline. Make Yii's
API bearer-protected by default, with explicit method-and-route exceptions using their own admission rules.
Keep Yii PSR-15 composition, native principal attachment and server-side authority; no Symfony firewall port.
Leave Agent/HMAC, account email change, public registration, production mail and deployment out of this slice.
The owner also added realtime updates from committed domain events to the first slice. See
[WF-007](WF-007-messenger-scheduling-and-mercure-contract.md#first-slice-realtime-scope) for publication and
subscription decisions. This does not adopt Symfony's planned Mercure claim or settle hub credentials in WF-005.
Yii's approved middleware and admission order is recorded below. No implementation is authorized.

### Approved lifetimes

Keep Symfony's configured lifetimes: 15 minutes per access JWT; 1 day idle and 2 days absolute for an ordinary
refresh session; 30 days idle and 1 calendar year absolute for an explicitly remembered session. The absolute
limit is measured from session creation and must not move on refresh. Idle and absolute limits both apply;
revocation and current authority are checked independently of expiry. Qualification must prove the configured
limits through real Yii session behavior. This does not change cookie admission.

### Approved signing and key rotation

Use a distinct server-only access JWT signing key per Yii installation. Do not share it across installations or
reuse it for CSRF, refresh credentials, realtime subscriptions, or future Agent credentials. Fail closed when the
key is missing or invalid; do not expose keys, token values or raw credentials in configuration responses or logs.
Explicit rotation immediately invalidates access JWTs signed by the old key, with no verification grace period.
It does not by itself revoke refresh sessions: a still-valid session may obtain a new access token through normal
refresh admission. Incident-driven session revocation is a separate action. Verify that old access tokens fail
and a still-valid admitted refresh still works after rotation. This decision does not set hub signing policy.

### Approved concurrent refresh outcome

Match Symfony and [Fight Agent OS](https://github.com/johnnickell/fight-agent-os/blob/e0c6ff8b42f6233db3b6d20913c0658389840c0f/src/Adapter/Http/Action/Api/V1/Auth/RefreshAction.php#L43).
One refresh wins and replaces the cookie. If the released lifecycle classifies the already-used most recent
credential within five seconds as a concurrent loss, return `409 State conflict.` without issuing tokens,
changing cookies, revoking the session, or retrying automatically. The window does not make the old credential
valid. Preserve the terminal replay outcome separately. Verify the winner and loser through real Yii session
requests, including no `Set-Cookie` on the loser. No server retry is allowed. The original discussion also
proposed no automatic browser retry; the owner has since approved the released package's bounded browser
recovery below. Keep the server-side rules unchanged.

### Approved unexpected refresh and browser recovery behavior

The [Agent OS refresh responder](https://github.com/johnnickell/fight-agent-os/blob/e0c6ff8b42f6233db3b6d20913c0658389840c0f/src/Adapter/Http/Responder/Api/V1/Auth/SessionLifecycleResponder.php#L86)
returns a redacted `500` for an unexpected refresh error and clears the refresh and CSRF cookies; only a declared
availability failure takes its `503` path. Neither result establishes server revocation or rollback. The
[sourced browser coordinator in the published package](https://github.com/johnnickell/fight-agent-os/blob/ab38fc447df6ac406222e161f8f548adc9c61100/packages/react/src/features/auth/SessionCoordinator.ts#L196)
clears in-memory access and ordinarily shows a degraded connection state on that first server failure rather than
immediately routing to sign-in. The eventual recovery after cookies have been cleared requires sign-in; don't
claim an immediate redirect is Agent OS behavior. Yii will match the redacted `500` and cookie clearing for an
unexpected refresh failure without implying server revocation or rollback. This does not add a new `503` contract
to Yii. Keep the published package's browser state without a Yii-specific redirect.

The same published coordinator can perform one bounded browser recovery request after a `409`, using the browser's
current HttpOnly cookie if another tab has not supplied a fresh access token. This corrects the earlier assumption
that the package never automatically makes a second request. It does not replay a saved old cookie, and the
server does not retry the original operation. The owner approved this published behavior for both cases without
Yii-specific overrides. Future Yii browser evidence must demonstrate these outcomes; source inspection is not a Yii pass.

### Approved cookie mutation order

For cookie mutation routes, enforce exact Origin and nonce-bound CSRF proof before decoding or validating JSON.
This follows the [accepted Symfony account input](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/src/Adapter/Account/Http/AccountAuthInput.php#L207),
not Agent OS's placement of endpoint-specific CSRF after input validation. If the CSRF proof and JSON body are
both invalid, the request must fail at admission without exposing body validation results or dispatching work.
Verify both the combined failure and malformed JSON with valid admission through the Yii entrypoint.

### Approved wider request admission order

1. Wrap the API in Yii's safe JSON error and response boundary, including failures before Actions. Apply shared
   HTTPS and cross-origin policy before routing. Trust no forwarded headers by default; if deployment needs a
   trusted proxy, qualify explicit proxy addresses and headers before enabling them.
2. Resolve the exact route and method before route-specific credential admission. For requests admitted by shared
   transport/origin policy, unknown routes and wrong methods keep their own status and `Allow` header where
   applicable. The HTML fallback must not catch API paths.
3. Require bearer by default and resolve the live User, session, and current authority once per protected request.
   Reserve no-bearer exceptions by method and route for CSRF/form reads and login, activation, refresh, logout,
   and the two reset operations. Apply the route's Fetch Metadata and media/size rules; for cookie mutations
   preserve the approved CSRF-before-JSON order and do not accept bearer as an alternative. Password change
   and `/me` remain bearer routes.
4. Validate admitted input and apply the operation's rate limits before expensive credential work or mutation.
   Keep generic credential/recovery responses and secret-safe diagnostics. Enforce fresh permission, target, and
   write-time invariants through server-side application policy; Yii middleware attaches context and applies
   route admission, not domain policy. WF-006 still owns the detailed authority mapping.

Carry forward the shipped [Symfony admission budgets and dimensions](https://github.com/johnnickell/project-symfony/blob/29ec802d2998ce5dfd37082ec2d8738012cbd6d7/src/Adapter/Account/Http/AccountAuthAttempts.php):
independent endpoint and trusted-peer rate limits, login and reset identity limits without account disclosure, and
invitation limits scoped to the admitting actor and operation. Yii owns the backing store and validated peer source;
do not derive an identity or trusted address from unchecked client headers. A change to observable budgets or denial
responses needs an explicit contract decision, not a side effect of the Yii middleware order.

## Implementation evidence to carry forward

- Check the approved order through Yii's actual web entrypoint, including correct API JSON route and method errors,
  combined CSRF/body failures, allowed and refused auth routes, trusted-origin/proxy policy, and rate limits that
  cannot disclose whether an account exists. Wrong-origin or denied requests must not dispatch business work.
- Verify successful and rejected account journeys against the pinned Symfony reference: expiry, rotation, stale or
  disabled authority, in-memory access and safe cookie issuance and clearing, current-session protection, bounded
  refresh conflict, terminal replay, and uncertain refresh failure. Confirm the published browser behavior and
  unchanged business state on refusal; do not treat cookies clearing as proof of server rollback or revocation.
- Verify fail-closed configuration and redacted diagnostics. Keep detailed permission and target mapping in WF-006
  and realtime subscription/publication policy in WF-007.

The owner approved closing WF-005 on the first-slice design and request admission order, with the evidence above
carried forward to implementation. This is not runtime verification or implementation authority.

## Resolution boundary

This ticket adopts the Symfony-led external security contract and settles Yii-specific enforcement seams. It may not
weaken or independently fork wire semantics, add self-registration, implement authentication, or place authorization
policy in Actions, middleware, or the client.
