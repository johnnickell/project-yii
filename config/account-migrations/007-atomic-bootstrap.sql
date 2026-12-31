ALTER TABLE account_activation_grant
    ADD COLUMN bootstrap boolean NOT NULL DEFAULT false,
    ADD COLUMN revoked_at timestamptz,
    ADD COLUMN generation bigint GENERATED ALWAYS AS IDENTITY,
    DROP CONSTRAINT account_activation_grant_user_id_key;

CREATE UNIQUE INDEX account_activation_grant_one_issued
    ON account_activation_grant (user_id) WHERE consumed_at IS NULL AND revoked_at IS NULL;
CREATE INDEX account_activation_grant_latest ON account_activation_grant (user_id, generation DESC);

-- This record must outlive the User, invitation and audit. Do not add foreign keys or update it.
CREATE TABLE account_bootstrap_evidence (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    system_id uuid NOT NULL,
    user_id uuid NOT NULL,
    delivery_id uuid NOT NULL,
    occurred_at timestamptz NOT NULL,
    marked boolean NOT NULL DEFAULT true
);

-- Preserve already completed installations and their original, unmarked delivery. Leave partial attempts alone.
INSERT INTO account_bootstrap_evidence (system_id, user_id, delivery_id, occurred_at, marked)
SELECT r.actor_id, r.user_id, r.delivery_id, a.occurred_at, false
FROM account_first_administrator r
JOIN account_audit a ON a.id = r.assignment_audit_id
WHERE r.phase = 'complete';
