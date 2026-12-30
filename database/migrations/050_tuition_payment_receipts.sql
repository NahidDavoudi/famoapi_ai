-- =============================================================================
-- Migration 050: Student Card-to-Card Tuition Payment Receipts
-- Target Engine: MySQL 8.0+ / 8.4+
-- =============================================================================
-- Note: tuition_payments is strictly immutable (append-only via triggers in 022).
-- Student-submitted card transfer receipts are staged here with status
-- ('pending' | 'approved' | 'rejected'). Only when an admin approves a receipt
-- is an immutable ledger row inserted into tuition_payments (method='card_transfer').
-- =============================================================================

CREATE TABLE IF NOT EXISTS tuition_payment_receipts (
    id                  BIGINT UNSIGNED                         NOT NULL AUTO_INCREMENT,
    student_id          INT                                     NOT NULL,
    term_id             BIGINT UNSIGNED                         NOT NULL,
    amount              BIGINT UNSIGNED                         NOT NULL COMMENT 'Integer Toman',
    paid_on             DATE                                    NOT NULL,
    tracking_code       VARCHAR(100)                            DEFAULT NULL,
    file_path           VARCHAR(255)                            NOT NULL,
    note                VARCHAR(500)                            DEFAULT NULL,
    status              ENUM('pending','approved','rejected')   NOT NULL DEFAULT 'pending',
    reviewed_by_user_id INT                                     DEFAULT NULL,
    reviewed_at         DATETIME                                DEFAULT NULL,
    rejection_reason    VARCHAR(500)                            DEFAULT NULL,
    approved_payment_id BIGINT UNSIGNED                         DEFAULT NULL,
    created_at          DATETIME                                NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME                                NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_tuition_receipts_student_status (student_id, status, created_at),
    KEY idx_tuition_receipts_term_status (term_id, status),
    KEY idx_tuition_receipts_status_created (status, created_at),
    CONSTRAINT fk_tuition_receipts_student
        FOREIGN KEY (student_id) REFERENCES students(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_tuition_receipts_term
        FOREIGN KEY (term_id) REFERENCES tuition_terms(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_tuition_receipts_payment
        FOREIGN KEY (approved_payment_id) REFERENCES tuition_payments(id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;
