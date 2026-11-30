-- =====================================================================
-- 0001  Access control: roles, permissions, users, login security
-- =====================================================================
-- Conventions for every table in this schema:
--   * InnoDB, utf8mb4_unicode_ci
--   * DATETIME columns hold UTC (the app sets the session time zone to +00:00)
--   * money = DECIMAL(14,2); averaged unit cost = DECIMAL(14,4)
--   * foreign keys are ON DELETE RESTRICT: nothing that history depends on
--     can be deleted; records are deactivated or reversed instead.
-- =====================================================================

CREATE TABLE roles (
    id              TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code            VARCHAR(30)  NOT NULL COMMENT 'warehouse | finance | owner | admin',
    name            VARCHAR(50)  NOT NULL,
    description     VARCHAR(255) NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_code (code),
    UNIQUE KEY uq_roles_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The four business roles. Fixed set, seeded.';

CREATE TABLE permissions (
    id              SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code            VARCHAR(60)  NOT NULL COMMENT 'e.g. sales.create',
    module          VARCHAR(40)  NOT NULL COMMENT 'Row of the permission matrix',
    description     VARCHAR(255) NOT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every action a route can require. Seeded from the permission matrix.';

CREATE TABLE role_permissions (
    role_id         TINYINT UNSIGNED  NOT NULL,
    permission_id   SMALLINT UNSIGNED NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (role_id, permission_id),
    KEY idx_role_permissions_permission (permission_id),
    CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles (id)
        ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions (id)
        ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which role holds which permission (pure mapping table).';

CREATE TABLE users (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_id               TINYINT UNSIGNED NOT NULL,
    username              VARCHAR(50)  NOT NULL,
    email                 VARCHAR(190) NOT NULL,
    full_name             VARCHAR(120) NOT NULL,
    password_hash         VARCHAR(255) NOT NULL COMMENT 'password_hash() output, never plain text',
    is_active             TINYINT(1)   NOT NULL DEFAULT 1,
    must_change_password  TINYINT(1)   NOT NULL DEFAULT 0,
    failed_login_count    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until          DATETIME     NULL,
    last_login_at         DATETIME     NULL,
    last_login_ip         VARCHAR(45)  NULL,
    password_changed_at   DATETIME     NULL,
    deactivated_at        DATETIME     NULL,
    created_by            INT UNSIGNED NULL COMMENT 'NULL = created by the setup script',
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role (role_id),
    KEY idx_users_active (is_active),
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_users_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_users_active_flag CHECK (is_active IN (0, 1)),
    CONSTRAINT chk_users_deactivated CHECK (is_active = 1 OR deactivated_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='System accounts. Never deleted; deactivated instead.';

CREATE TABLE login_attempts (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED NULL COMMENT 'NULL when the username/email matched no account',
    identifier      VARCHAR(190) NOT NULL COMMENT 'Username or email that was typed',
    ip_address      VARCHAR(45)  NOT NULL,
    user_agent      VARCHAR(255) NULL,
    success         TINYINT(1)   NOT NULL,
    failure_reason  VARCHAR(40)  NULL COMMENT 'bad_password | unknown_user | locked | inactive',
    attempted_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_identifier (identifier, attempted_at),
    KEY idx_login_attempts_ip (ip_address, attempted_at),
    KEY idx_login_attempts_user (user_id, attempted_at),
    CONSTRAINT fk_login_attempts_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_login_attempts_success CHECK (success IN (0, 1)),
    CONSTRAINT chk_login_attempts_reason CHECK (success = 1 OR failure_reason IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every login try. Drives lockout and is the login history.';

CREATE TABLE password_resets (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED NOT NULL,
    token_hash      CHAR(64)     NOT NULL COMMENT 'SHA-256 of the token; the token itself is never stored',
    requested_ip    VARCHAR(45)  NULL,
    issued_by       INT UNSIGNED NULL COMMENT 'Admin who issued it; NULL = self-service email',
    expires_at      DATETIME     NOT NULL,
    used_at         DATETIME     NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (user_id, created_at),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_password_resets_issued_by FOREIGN KEY (issued_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One-time password reset tokens (hashed).';

CREATE TABLE user_sessions (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id          INT UNSIGNED NOT NULL,
    session_id_hash  CHAR(64)     NOT NULL COMMENT 'SHA-256 of the PHP session id',
    ip_address       VARCHAR(45)  NOT NULL,
    user_agent       VARCHAR(255) NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at       DATETIME     NULL COMMENT 'Set by logout or by an Admin forcing a sign-out',
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_sessions_sid (session_id_hash),
    KEY idx_user_sessions_user (user_id, revoked_at),
    CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Active sign-ins, so an Admin can see and revoke them.';
