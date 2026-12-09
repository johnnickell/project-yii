CREATE TABLE account_permission (
    id uuid PRIMARY KEY,
    name text NOT NULL UNIQUE,
    tier text NOT NULL CHECK (tier IN ('ADMIN_SAFE', 'SUPER_ADMIN_ONLY')),
    managed boolean NOT NULL CHECK (managed OR tier = 'ADMIN_SAFE'),
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL
);

CREATE TABLE account_role (
    id uuid PRIMARY KEY,
    name text NOT NULL UNIQUE,
    managed boolean NOT NULL CHECK (managed OR name <> 'ROLE_SUPER_ADMIN'),
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    incarnation uuid NOT NULL,
    revision bigint NOT NULL CHECK (revision > 0)
);

CREATE TABLE account_role_permission (
    role_id uuid NOT NULL REFERENCES account_role ON DELETE CASCADE,
    permission_id uuid NOT NULL REFERENCES account_permission,
    PRIMARY KEY (role_id, permission_id)
);
CREATE INDEX account_role_permission_reference ON account_role_permission (permission_id);
