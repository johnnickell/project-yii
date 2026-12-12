ALTER TABLE account_activation_grant
    ADD COLUMN consumed_at timestamptz,
    DROP CONSTRAINT account_activation_grant_status_check,
    ADD CONSTRAINT account_activation_grant_status_check CHECK (
        status IN ('pending', 'claimed', 'retry_pending', 'delivered', 'permanent_failure', 'expired', 'invalidated')
    ),
    ADD CONSTRAINT account_activation_grant_consumption CHECK (
        consumed_at IS NULL OR (consumed_at < expires_at AND ciphertext IS NULL)
    );

ALTER TABLE account_user
    ADD COLUMN state text NOT NULL DEFAULT 'pending_activation'
        CHECK (state IN ('pending_activation', 'active', 'disabled', 'deleted')),
    ADD COLUMN password_hash text,
    ADD COLUMN authentication_version integer NOT NULL DEFAULT 1 CHECK (authentication_version >= 1),
    ADD COLUMN authentication_revision integer NOT NULL DEFAULT 0 CHECK (authentication_revision >= 0),
    ADD CONSTRAINT account_user_password_state CHECK (
        (state <> 'pending_activation' OR password_hash IS NULL) AND (state <> 'active' OR password_hash IS NOT NULL)
    );

CREATE TABLE account_refresh_session (
    id uuid PRIMARY KEY,
    user_id uuid NOT NULL REFERENCES account_user,
    authentication_version integer NOT NULL CHECK (authentication_version >= 1),
    remembered boolean NOT NULL,
    revoked boolean NOT NULL,
    created_at timestamptz NOT NULL,
    activity_at timestamptz NOT NULL,
    idle_expires_at timestamptz NOT NULL,
    absolute_expires_at timestamptz NOT NULL,
    revision integer NOT NULL CHECK (revision >= 0),
    CHECK (created_at <= activity_at AND activity_at < idle_expires_at AND idle_expires_at <= absolute_expires_at)
);

-- The current digest is the last row. Keep all digests as replay evidence and unique across families.
CREATE TABLE account_refresh_credential (
    digest text PRIMARY KEY CHECK (digest ~ '^[0-9a-f]{64}$'),
    session_id uuid NOT NULL REFERENCES account_refresh_session,
    generation integer NOT NULL CHECK (generation >= 0),
    UNIQUE (session_id, generation)
);
