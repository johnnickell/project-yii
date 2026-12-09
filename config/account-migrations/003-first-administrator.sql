CREATE TABLE account_user (
    id uuid PRIMARY KEY,
    email text NOT NULL UNIQUE,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    assignment_revision integer NOT NULL CHECK (assignment_revision >= 0)
);

-- A v2 catalog can already contain authoritative references. Preserve them on upgrade.
ALTER TABLE account_user_role ADD CONSTRAINT account_user_role_user
    FOREIGN KEY (user_id) REFERENCES account_user NOT VALID;

CREATE TABLE account_activation_grant (
    id uuid PRIMARY KEY,
    user_id uuid NOT NULL UNIQUE REFERENCES account_user,
    origin text NOT NULL CHECK (origin = 'private_invitation'),
    credential_hash text NOT NULL UNIQUE CHECK (length(credential_hash) = 64),
    expires_at timestamptz NOT NULL,
    revision integer NOT NULL CHECK (revision >= 0),
    delivery_id uuid NOT NULL UNIQUE,
    email text NOT NULL,
    ciphertext text,
    due_at timestamptz NOT NULL,
    status text NOT NULL CHECK (status IN ('pending', 'claimed', 'retry_pending', 'delivered', 'permanent_failure', 'expired')),
    claim_token uuid,
    claimed_at timestamptz,
    lease_until timestamptz,
    attempts integer NOT NULL CHECK (attempts >= 0),
    last_attempt_at timestamptz,
    last_outcome_at timestamptz,
    last_failure text,
    CHECK ((status = 'claimed') = (claim_token IS NOT NULL)),
    CHECK ((claim_token IS NULL AND claimed_at IS NULL AND lease_until IS NULL)
        OR (claim_token IS NOT NULL AND claimed_at IS NOT NULL AND lease_until IS NOT NULL)),
    CHECK ((status IN ('pending', 'claimed', 'retry_pending')) = (ciphertext IS NOT NULL))
);

CREATE TABLE account_first_administrator (
    singleton boolean PRIMARY KEY CHECK (singleton),
    user_id uuid NOT NULL UNIQUE,
    email text NOT NULL,
    actor_id uuid NOT NULL,
    role_id uuid NOT NULL REFERENCES account_role,
    phase text NOT NULL CHECK (phase IN ('reserved', 'invited', 'assigned', 'complete')),
    delivery_id uuid UNIQUE REFERENCES account_activation_grant(delivery_id),
    invitation_audit_id uuid UNIQUE REFERENCES account_audit,
    assignment_audit_id uuid UNIQUE REFERENCES account_audit,
    CHECK ((phase = 'reserved') = (delivery_id IS NULL AND invitation_audit_id IS NULL)),
    CHECK (phase = 'reserved' OR (delivery_id IS NOT NULL AND invitation_audit_id IS NOT NULL)),
    CHECK ((phase IN ('assigned', 'complete')) = (assignment_audit_id IS NOT NULL))
);
