-- =====================================================================
-- 0004  Purchasing (stock-in) and supplier payments
-- =====================================================================
-- Line arithmetic is enforced by the database itself:
--   line_total = qty * unit_cost - discount      (workbook: Cost x Qty - Discount)
--   total      = subtotal - discount
-- so a bug or a tampered request cannot store an inconsistent document.
-- =====================================================================

CREATE TABLE purchases (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    po_number            VARCHAR(30)  NOT NULL COMMENT 'PO-YYYYMMDD-####',
    supplier_id          INT UNSIGNED NOT NULL,
    supplier_invoice_no  VARCHAR(60)  NULL,
    purchase_date        DATE         NOT NULL,
    subtotal             DECIMAL(14,2) NOT NULL COMMENT 'Sum of line totals',
    discount             DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Whole-document discount',
    total                DECIMAL(14,2) NOT NULL,
    amount_paid          DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    payment_status       ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
    status               ENUM('completed','reversed') NOT NULL DEFAULT 'completed',
    remarks              VARCHAR(500) NULL,
    idempotency_key      VARCHAR(64)  NULL COMMENT 'One-time form token; blocks double submission',
    reversed_by          INT UNSIGNED NULL,
    reversed_at          DATETIME     NULL,
    reversal_reason      VARCHAR(500) NULL,
    created_by           INT UNSIGNED NOT NULL,
    created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_purchases_po_number (po_number),
    UNIQUE KEY uq_purchases_idempotency (idempotency_key),
    KEY idx_purchases_date (purchase_date),
    KEY idx_purchases_supplier_date (supplier_id, purchase_date),
    KEY idx_purchases_status (status, payment_status),
    CONSTRAINT fk_purchases_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_purchases_reversed_by FOREIGN KEY (reversed_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_purchases_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_purchases_amounts CHECK (subtotal >= 0 AND discount >= 0 AND discount <= subtotal),
    CONSTRAINT chk_purchases_total CHECK (total = subtotal - discount),
    CONSTRAINT chk_purchases_paid CHECK (amount_paid >= 0 AND amount_paid <= total),
    CONSTRAINT chk_purchases_payment_status CHECK (
        (payment_status = 'unpaid'  AND amount_paid = 0)
        OR (payment_status = 'partial' AND amount_paid > 0 AND amount_paid < total)
        OR (payment_status = 'paid'    AND amount_paid = total)
    ),
    CONSTRAINT chk_purchases_reversed CHECK (
        status = 'completed'
        OR (reversed_by IS NOT NULL AND reversed_at IS NOT NULL AND reversal_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Stock-in documents. Never edited after saving; reversed instead.';

CREATE TABLE purchase_items (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    purchase_id     INT UNSIGNED NOT NULL,
    product_id      INT UNSIGNED NOT NULL,
    qty             INT UNSIGNED NOT NULL,
    unit_cost       DECIMAL(14,2) NOT NULL COMMENT 'Cost on the supplier invoice, frozen',
    discount        DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    line_total      DECIMAL(14,2) NOT NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_purchase_items_product (purchase_id, product_id),
    KEY idx_purchase_items_product (product_id),
    CONSTRAINT fk_purchase_items_purchase FOREIGN KEY (purchase_id) REFERENCES purchases (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_purchase_items_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_purchase_items_qty CHECK (qty > 0),
    CONSTRAINT chk_purchase_items_cost CHECK (unit_cost >= 0),
    CONSTRAINT chk_purchase_items_discount CHECK (discount >= 0 AND discount <= qty * unit_cost),
    CONSTRAINT chk_purchase_items_total CHECK (line_total = qty * unit_cost - discount)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Lines of a purchase. Immutable once written.';

CREATE TABLE supplier_payments (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id           INT UNSIGNED NOT NULL,
    purchase_id           INT UNSIGNED NULL COMMENT 'NULL = deposit not tied to one purchase (workbook style)',
    financial_account_id  SMALLINT UNSIGNED NOT NULL,
    payment_date          DATE         NOT NULL,
    amount                DECIMAL(14,2) NOT NULL,
    payment_method        ENUM('cash','gcash','bank_transfer','cheque') NOT NULL,
    reference_no          VARCHAR(60)  NULL,
    remarks               VARCHAR(255) NULL,
    status                ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
    reversed_by           INT UNSIGNED NULL,
    reversed_at           DATETIME     NULL,
    reversal_reason       VARCHAR(500) NULL,
    created_by            INT UNSIGNED NOT NULL,
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_supplier_payments_supplier_date (supplier_id, payment_date),
    KEY idx_supplier_payments_purchase (purchase_id),
    KEY idx_supplier_payments_account (financial_account_id),
    CONSTRAINT fk_supplier_payments_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_supplier_payments_purchase FOREIGN KEY (purchase_id) REFERENCES purchases (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_supplier_payments_account FOREIGN KEY (financial_account_id) REFERENCES financial_accounts (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_supplier_payments_reversed_by FOREIGN KEY (reversed_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_supplier_payments_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_supplier_payments_amount CHECK (amount > 0),
    CONSTRAINT chk_supplier_payments_reversed CHECK (
        status = 'posted'
        OR (reversed_by IS NOT NULL AND reversed_at IS NOT NULL AND reversal_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Money paid to suppliers: the workbook''s "BALANCE TO SUPPLIER" deposits.';
