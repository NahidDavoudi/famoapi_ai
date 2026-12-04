-- =============================================================================
-- Migration 022: Tuition Management System (Terms, Immutable Payments & Audit)
-- Target Engine: MySQL 8.0+ / 8.4+
-- =============================================================================
-- NOTE on Migrator compatibility:
--   App\Core\Migrator::splitStatements() splits statements on semicolons and
--   does not support the MySQL CLI `DELIMITER` directive. All four immutability
--   triggers therefore use single-statement trigger bodies (valid in MySQL 8.0+
--   without BEGIN ... END) so PDO executes each trigger cleanly.
-- =============================================================================

CREATE TABLE IF NOT EXISTS tuition_terms (
    id                BIGINT UNSIGNED                 NOT NULL AUTO_INCREMENT,
    subscription_id   INT                             NOT NULL,
    term_number       INT                             NOT NULL,
    start_date        DATE                            NOT NULL,
    end_date          DATE                            NOT NULL,
    due_date          DATE                            NOT NULL,
    amount            BIGINT UNSIGNED                 NOT NULL COMMENT 'Integer Toman; 0 means exempt',
    adjustment_reason VARCHAR(500)                    DEFAULT NULL,
    status            ENUM('open','closed','cancelled') NOT NULL DEFAULT 'open',
    created_by        INT                             DEFAULT NULL,
    created_at        DATETIME                        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME                        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tuition_terms_sub_num (subscription_id, term_number),
    KEY idx_tuition_terms_due_status (due_date, status),
    KEY idx_tuition_terms_sub_status (subscription_id, status, term_number),
    CONSTRAINT fk_tuition_terms_subscription
        FOREIGN KEY (subscription_id) REFERENCES subscriptions(id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS tuition_payments (
    id                  BIGINT UNSIGNED                             NOT NULL AUTO_INCREMENT,
    term_id             BIGINT UNSIGNED                             NOT NULL,
    kind                ENUM('payment','reversal')                  NOT NULL DEFAULT 'payment',
    amount              BIGINT                                      NOT NULL COMMENT 'Positive for payment, negative for reversal (Toman)',
    reverses_payment_id BIGINT UNSIGNED                             DEFAULT NULL,
    paid_on             DATE                                        NOT NULL,
    method              ENUM('cash','card_transfer','gateway')      NOT NULL,
    reference           VARCHAR(100)                                DEFAULT NULL,
    note                VARCHAR(500)                                DEFAULT NULL,
    recorded_by_user_id INT                                         NOT NULL,
    client_uuid         CHAR(36)                                    NOT NULL,
    created_at          DATETIME                                    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tuition_payments_client_uuid (client_uuid),
    UNIQUE KEY uq_tuition_payments_reverses (reverses_payment_id),
    KEY idx_tuition_payments_term (term_id, created_at),
    KEY idx_tuition_payments_paid_on (paid_on),
    CONSTRAINT fk_tuition_payments_term
        FOREIGN KEY (term_id) REFERENCES tuition_terms(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_tuition_payments_reverses
        FOREIGN KEY (reverses_payment_id) REFERENCES tuition_payments(id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS tuition_audit_log (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id INT             NOT NULL,
    actor_role    VARCHAR(32)     NOT NULL,
    entity_type   VARCHAR(40)     NOT NULL,
    entity_id     BIGINT UNSIGNED NOT NULL,
    action        VARCHAR(64)     NOT NULL,
    before_json   JSON            DEFAULT NULL,
    after_json    JSON            DEFAULT NULL,
    reason        VARCHAR(500)    DEFAULT NULL,
    ip_address    VARCHAR(45)     DEFAULT NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_tuition_audit_entity (entity_type, entity_id),
    KEY idx_tuition_audit_created (created_at),
    KEY idx_tuition_audit_actor (actor_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

-- -----------------------------------------------------------------------------
-- Immutability triggers (append-only financial ledger & audit log)
-- -----------------------------------------------------------------------------

DROP TRIGGER IF EXISTS trg_tuition_payments_no_update;
CREATE TRIGGER trg_tuition_payments_no_update
BEFORE UPDATE ON tuition_payments
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tuition_payments records are immutable and cannot be updated';

DROP TRIGGER IF EXISTS trg_tuition_payments_no_delete;
CREATE TRIGGER trg_tuition_payments_no_delete
BEFORE DELETE ON tuition_payments
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tuition_payments records are immutable and cannot be deleted';

DROP TRIGGER IF EXISTS trg_tuition_audit_log_no_update;
CREATE TRIGGER trg_tuition_audit_log_no_update
BEFORE UPDATE ON tuition_audit_log
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tuition_audit_log records are immutable and cannot be updated';

DROP TRIGGER IF EXISTS trg_tuition_audit_log_no_delete;
CREATE TRIGGER trg_tuition_audit_log_no_delete
BEFORE DELETE ON tuition_audit_log
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tuition_audit_log records are immutable and cannot be deleted';
