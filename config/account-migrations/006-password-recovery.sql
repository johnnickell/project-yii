CREATE TABLE account_password_reset (
    id uuid PRIMARY KEY,
    generation bigint GENERATED ALWAYS AS IDENTITY UNIQUE,
    user_id uuid NOT NULL REFERENCES account_user(id),
    credential_hash char(64) NOT NULL,
    authentication_version integer NOT NULL CHECK (authentication_version > 0),
    canonical_email_revision integer NOT NULL CHECK (canonical_email_revision >= 0),
    expires_at timestamptz NOT NULL,
    consumed_at timestamptz,
    revoked_at timestamptz,
    revision integer NOT NULL CHECK (revision >= 0),
    delivery_id uuid NOT NULL UNIQUE,
    email text NOT NULL,
    ciphertext text,
    due_at timestamptz NOT NULL,
    status text NOT NULL,
    claim_token uuid,
    claimed_at timestamptz,
    lease_until timestamptz,
    attempts integer NOT NULL CHECK (attempts >= 0),
    last_attempt_at timestamptz,
    last_outcome_at timestamptz,
    last_failure text,
    UNIQUE (user_id, credential_hash),
    CHECK (consumed_at IS NULL OR revoked_at IS NULL),
    CHECK ((consumed_at IS NULL AND revoked_at IS NULL) OR ciphertext IS NULL)
);

CREATE INDEX account_password_reset_latest ON account_password_reset (user_id, generation DESC);
