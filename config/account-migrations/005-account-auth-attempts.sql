CREATE TABLE account_auth_attempt (
    bucket char(64) PRIMARY KEY,
    attempts jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(attempts) = 'array' AND jsonb_array_length(attempts) <= 300),
    expires_at bigint NOT NULL
);

CREATE INDEX account_auth_attempt_expiry_idx ON account_auth_attempt (expires_at, bucket);
