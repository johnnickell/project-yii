CREATE TABLE account_user_role (
    user_id uuid NOT NULL,
    role_id uuid NOT NULL REFERENCES account_role,
    PRIMARY KEY (user_id, role_id)
);
CREATE INDEX account_user_role_reference ON account_user_role (role_id);

CREATE TABLE account_agent_permission (
    agent_id uuid NOT NULL,
    permission_id uuid NOT NULL REFERENCES account_permission,
    PRIMARY KEY (agent_id, permission_id)
);
CREATE INDEX account_agent_permission_reference ON account_agent_permission (permission_id);

CREATE TABLE account_feature_permission (
    feature_id uuid PRIMARY KEY,
    permission_id uuid NOT NULL REFERENCES account_permission
);
CREATE INDEX account_feature_permission_reference ON account_feature_permission (permission_id);

CREATE TABLE account_audit (
    id uuid PRIMARY KEY,
    occurred_at timestamptz NOT NULL,
    evidence jsonb NOT NULL
);

CREATE FUNCTION account_check_membership_tier() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (SELECT tier FROM account_permission WHERE id = NEW.permission_id) = 'SUPER_ADMIN_ONLY' THEN
        IF TG_TABLE_NAME = 'account_role_permission' THEN
            IF EXISTS (SELECT 1 FROM account_role WHERE id = NEW.role_id AND managed AND name = 'ROLE_SUPER_ADMIN') THEN
                RETURN NEW;
            END IF;
        END IF;
        RAISE EXCEPTION 'Protected Permission cannot be assigned here.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END
$$;

CREATE TRIGGER account_role_membership_tier BEFORE INSERT OR UPDATE ON account_role_permission
    FOR EACH ROW EXECUTE FUNCTION account_check_membership_tier();
CREATE TRIGGER account_agent_membership_tier BEFORE INSERT OR UPDATE ON account_agent_permission
    FOR EACH ROW EXECUTE FUNCTION account_check_membership_tier();
