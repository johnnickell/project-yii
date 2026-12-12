# Yii account console: sign-in and session recovery

**Existing implementation:** `7c5ad5b296288e8356b0b0f75c206a19c4f3b4bf`. Solid arrows show runtime calls, dashed arrows show responses. The diagram groups the activation and sign-in paths; it does not depict every request.

```mermaid
sequenceDiagram
    participant UI as Yii shell and React Foundation
    participant API as Yii account HTTP boundary
    participant AC as Fight AccessControl services
    participant DB as Yii PostgreSQL adapters
    Note over UI: Opening the invitation does not submit it
    UI ->> API: Activate on submit or sign in
    Note over API: Check origin and CSRF before reading the mutation body
    API ->> AC: Activate or sign in
    AC ->> DB: Persist authentication and session changes
    API -->> UI: Access data and two separate secure cookies
    UI ->> API: Bearer-only GET /me
    API ->> AC: Resolve current User and session authority
    API -->> UI: Current identity or refusal
    UI ->> API: On reload, refresh with cookies and CSRF proof
    API ->> AC: Attempt session rotation once
    AC ->> DB: Read and conditionally rotate the session
    alt Rotation succeeds
        API -->> UI: 200 with access data and replacement refresh cookie
    else Concurrent loser
        API -->> UI: 409 with no access data or cookie changes
        Note over UI: At most one automatic conflict recovery
    else Unexpected failure
        API -->> UI: Redacted 500 and two clearing cookies
        Note over UI: Connection interrupted, retry only on request
    end
```

| Step | Source trace |
| --- | --- |
| Browser entry | [`client/app.tsx`](../../client/app.tsx) captures and retires the invitation fragment, uses `ActivationJourney` on `/activate`, and keeps `SessionHost` above the login and account screens. The published client owns session recovery. |
| Request admission | [`RoutingProvider`](../../src/Adapter/Container/RoutingProvider.php) binds the routes. [`AccountApiBoundary::process()`](../../src/Adapter/Http/Account/AccountApiBoundary.php) checks origin before routing. [`AccountMutationInput::object()`](../../src/Adapter/Http/Account/AccountMutationInput.php) checks nonce-bound CSRF before body handling. |
| Mutation and storage | [`AccountMutationAction`](../../src/Adapter/Http/Account/AccountMutationAction.php) calls published `UserAuthentication` and `SessionLifecycle` services. [`HttpApplicationProvider`](../../src/Adapter/Container/HttpApplicationProvider.php) composes those services with the Yii adapters, including [`AccountRefreshSessions::replace()`](../../src/Adapter/Persistence/Account/AccountRefreshSessions.php). |
| Response and identity | [`AccountSessionResponder`](../../src/Adapter/Http/Account/AccountSessionResponder.php) owns the token, conflict and clearing responses. [`AccountIdentityAction`](../../src/Adapter/Http/Account/AccountIdentityAction.php) resolves current authority inside the fenced read, not from browser state. |

This view omits invitation delivery, CSRF bootstrap and form metadata requests, logout, terminal replay, and limit and audit details. It is a source trace, not proof of transaction overlap or of stored revocation after cookie clearing. See [account setup](../account-setup.md) for operator steps and [TASK-00019](../../planning/tasks/00019-TASK.md) for verification and its limits.
