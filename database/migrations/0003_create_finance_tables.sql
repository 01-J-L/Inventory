-- =====================================================================
-- 0003  Finance: money accounts, funds ledger, expenses
-- =====================================================================
-- Every peso that moves is one row in funds_transactions (signed by
-- direction). An account balance is always computed as
--   SUM(amount WHERE direction='in') - SUM(amount WHERE direction='out')
-- The opening balance is itself a dated 'opening_balance' transaction,
-- so it has a date, a source and an author (unlike the constant hidden
-- in the workbook's COMPANY FUNDS formula).
-- =====================================================================

CREATE TABLE financial_accounts (
    id              SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name            VARCHAR(80)  NOT NULL COMMENT 'e.g. Cash on Hand, BDO Savings, GCash',
    account_type    ENUM('cash','bank','ewallet') NOT NULL,
    account_last4   CHAR(4)      NULL COMMENT 'Last 4 digits only; full account numbers are never stored',
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_financial_accounts_name (name),
    CONSTRAINT chk_financial_accounts_last4 CHECK (account_last4 IS NULL OR account_last4 REGEXP '^[0-9]{4}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Places money is kept (Q7).';

CREATE TABLE funds_transactions (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    financial_account_id  SMALLINT UNSIGNED NOT NULL,
    txn_date              DATE         NOT NULL COMMENT 'Business date of the movement',
    direction             ENUM('in','out') NOT NULL,
    amount                DECIMAL(14,2) NOT NULL,
    txn_type              ENUM(
                            'opening_balance',
                            'sale_payment',
                            'distributor_payment',
                            'supplier_payment',
                            'expense',
                            'transfer',
                            'capital',
                            'withdrawal',
                            'adjustment',
                            'reversal'
                          ) NOT NULL,
    source_type           VARCHAR(40)  NULL COMMENT 'Table of the document that caused it, e.g. payments',
    source_id             BIGINT UNSIGNED NULL COMMENT 'Row id in source_type',
    reference_no          VARCHAR(60)  NULL COMMENT 'OR / bank / GCash reference',
    description           VARCHAR(255) NOT NULL,
    reverses_id           BIGINT UNSIGNED NULL COMMENT 'The transaction this one cancels',
    created_by            INT UNSIGNED NOT NULL,
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_funds_transactions_reverses (reverses_id),
    KEY idx_funds_transactions_account_date (financial_account_id, txn_date),
    KEY idx_funds_transactions_date (txn_date),
    KEY idx_funds_transactions_source (source_type, source_id),
    KEY idx_funds_transactions_type (txn_type, txn_date),
    CONSTRAINT fk_funds_transactions_account FOREIGN KEY (financial_account_id) REFERENCES financial_accounts (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_funds_transactions_reverses FOREIGN KEY (reverses_id) REFERENCES funds_transactions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_funds_transactions_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_funds_transactions_amount CHECK (amount > 0),
    CONSTRAINT chk_funds_transactions_reversal CHECK (
        (txn_type = 'reversal' AND reverses_id IS NOT NULL)
        OR (txn_type <> 'reversal' AND reverses_id IS NULL)
    ),
    CONSTRAINT chk_funds_transactions_description CHECK (CHAR_LENGTH(TRIM(description)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only money ledger. Corrections are reversal rows, never edits.';

CREATE TABLE expense_categories (
    id              SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name            VARCHAR(80)  NOT NULL,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_expense_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Expense groupings. Empty until the business names them (Q9).';

CREATE TABLE expenses (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    expense_category_id   SMALLINT UNSIGNED NOT NULL,
    financial_account_id  SMALLINT UNSIGNED NOT NULL COMMENT 'Where the money came from',
    expense_date          DATE         NOT NULL,
    description           VARCHAR(255) NOT NULL,
    amount                DECIMAL(14,2) NOT NULL,
    payment_method        ENUM('cash','gcash','bank_transfer','cheque') NOT NULL,
    reference_no          VARCHAR(60)  NULL,
    attachment_path       VARCHAR(255) NULL COMMENT 'Relative to storage/private_uploads; never web-reachable',
    attachment_name       VARCHAR(190) NULL COMMENT 'Original file name, for display only',
    attachment_mime       VARCHAR(100) NULL,
    status                ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
    reversed_by           INT UNSIGNED NULL,
    reversed_at           DATETIME     NULL,
    reversal_reason       VARCHAR(500) NULL,
    created_by            INT UNSIGNED NOT NULL,
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_expenses_date (expense_date),
    KEY idx_expenses_category_date (expense_category_id, expense_date),
    KEY idx_expenses_account (financial_account_id),
    CONSTRAINT fk_expenses_category FOREIGN KEY (expense_category_id) REFERENCES expense_categories (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_expenses_account FOREIGN KEY (financial_account_id) REFERENCES financial_accounts (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_expenses_reversed_by FOREIGN KEY (reversed_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_expenses_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_expenses_amount CHECK (amount > 0),
    CONSTRAINT chk_expenses_reversed CHECK (
        status = 'posted'
        OR (reversed_by IS NOT NULL AND reversed_at IS NOT NULL AND reversal_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Business expenses. Each posts one outgoing funds transaction.';
