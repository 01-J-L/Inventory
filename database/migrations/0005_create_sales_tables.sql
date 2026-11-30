-- =====================================================================
-- 0005  Sales orders, order lines, customer payments
-- =====================================================================
-- unit_price and unit_cost are copied onto every line when the sale is
-- saved, so later price or cost changes never rewrite past profit
-- (fixes workbook problem #2).
--   line_total  = qty * unit_price - discount     (workbook: Retail x Qty - Discount)
--   line_cost   = ROUND(qty * unit_cost, 2)
--   line_profit = line_total - line_cost          (workbook: (Retail - Cost) x Qty - Discount)
-- =====================================================================

CREATE TABLE sales_orders (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_number     VARCHAR(30)  NOT NULL COMMENT 'SO-YYYYMMDD-####',
    customer_type    ENUM('distributor','walk_in') NOT NULL,
    distributor_id   INT UNSIGNED NULL,
    customer_name    VARCHAR(150) NULL COMMENT 'Optional name for walk-in buyers',
    order_date       DATETIME     NOT NULL COMMENT 'UTC',
    subtotal         DECIMAL(14,2) NOT NULL COMMENT 'Sum of line totals (after line discounts)',
    order_discount   DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total            DECIMAL(14,2) NOT NULL,
    amount_paid      DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    balance_due      DECIMAL(14,2) AS (total - amount_paid) STORED,
    payment_status   ENUM('unpaid','partial','paid') NOT NULL,
    status           ENUM('completed','voided') NOT NULL DEFAULT 'completed',
    remarks          VARCHAR(500) NULL,
    idempotency_key  VARCHAR(64)  NULL COMMENT 'One-time POS token; blocks double submission',
    voided_by        INT UNSIGNED NULL,
    voided_at        DATETIME     NULL,
    void_reason      VARCHAR(500) NULL,
    created_by       INT UNSIGNED NOT NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sales_orders_number (order_number),
    UNIQUE KEY uq_sales_orders_idempotency (idempotency_key),
    KEY idx_sales_orders_date_status (order_date, status),
    KEY idx_sales_orders_distributor_date (distributor_id, order_date),
    KEY idx_sales_orders_payment (payment_status, status),
    KEY idx_sales_orders_created_by (created_by),
    CONSTRAINT fk_sales_orders_distributor FOREIGN KEY (distributor_id) REFERENCES distributors (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_sales_orders_voided_by FOREIGN KEY (voided_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_sales_orders_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_sales_orders_customer CHECK (
        (customer_type = 'distributor' AND distributor_id IS NOT NULL)
        OR (customer_type = 'walk_in' AND distributor_id IS NULL)
    ),
    CONSTRAINT chk_sales_orders_amounts CHECK (subtotal >= 0 AND order_discount >= 0 AND order_discount <= subtotal),
    CONSTRAINT chk_sales_orders_total CHECK (total = subtotal - order_discount),
    CONSTRAINT chk_sales_orders_paid CHECK (amount_paid >= 0 AND amount_paid <= total),
    CONSTRAINT chk_sales_orders_walk_in_paid CHECK (customer_type <> 'walk_in' OR amount_paid = total),
    CONSTRAINT chk_sales_orders_payment_status CHECK (
        (payment_status = 'unpaid'  AND amount_paid = 0 AND total > 0)
        OR (payment_status = 'partial' AND amount_paid > 0 AND amount_paid < total)
        OR (payment_status = 'paid'    AND amount_paid = total)
    ),
    CONSTRAINT chk_sales_orders_voided CHECK (
        status = 'completed'
        OR (voided_by IS NOT NULL AND voided_at IS NOT NULL AND void_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='POS sales. Never deleted; voided with a reason, stock returned.';

CREATE TABLE sales_order_items (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sales_order_id   INT UNSIGNED NOT NULL,
    product_id       INT UNSIGNED NOT NULL,
    qty              INT UNSIGNED NOT NULL,
    unit_price       DECIMAL(14,2) NOT NULL COMMENT 'Selling price at the time of sale, frozen',
    unit_cost        DECIMAL(14,4) NOT NULL COMMENT 'Average cost at the time of sale, frozen',
    discount         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    line_total       DECIMAL(14,2) NOT NULL,
    line_cost        DECIMAL(14,2) NOT NULL,
    line_profit      DECIMAL(14,2) NOT NULL,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sales_order_items_product (sales_order_id, product_id),
    KEY idx_sales_order_items_product (product_id),
    CONSTRAINT fk_sales_order_items_order FOREIGN KEY (sales_order_id) REFERENCES sales_orders (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_sales_order_items_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_sales_order_items_qty CHECK (qty > 0),
    CONSTRAINT chk_sales_order_items_price CHECK (unit_price >= 0 AND unit_cost >= 0),
    CONSTRAINT chk_sales_order_items_discount CHECK (discount >= 0 AND discount <= qty * unit_price),
    CONSTRAINT chk_sales_order_items_total CHECK (line_total = qty * unit_price - discount),
    CONSTRAINT chk_sales_order_items_cost CHECK (line_cost = ROUND(qty * unit_cost, 2)),
    CONSTRAINT chk_sales_order_items_profit CHECK (line_profit = line_total - line_cost)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Lines of a sale with frozen price and cost. Immutable once written.';

CREATE TABLE payments (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sales_order_id        INT UNSIGNED NULL COMMENT 'NULL = distributor payment on account',
    distributor_id        INT UNSIGNED NULL,
    financial_account_id  SMALLINT UNSIGNED NOT NULL COMMENT 'Where the money went',
    payment_date          DATETIME     NOT NULL COMMENT 'UTC',
    payment_method        ENUM('cash','gcash','bank_transfer','cheque') NOT NULL,
    amount                DECIMAL(14,2) NOT NULL COMMENT 'Amount applied to the debt',
    amount_tendered       DECIMAL(14,2) NULL COMMENT 'Cash handed over (cash only)',
    change_due            DECIMAL(14,2) NULL,
    reference_no          VARCHAR(60)  NULL COMMENT 'GCash / bank / cheque reference',
    remarks               VARCHAR(255) NULL,
    status                ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
    reversed_by           INT UNSIGNED NULL,
    reversed_at           DATETIME     NULL,
    reversal_reason       VARCHAR(500) NULL,
    created_by            INT UNSIGNED NOT NULL,
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_payments_order (sales_order_id),
    KEY idx_payments_distributor_date (distributor_id, payment_date),
    KEY idx_payments_date (payment_date),
    KEY idx_payments_account (financial_account_id),
    CONSTRAINT fk_payments_order FOREIGN KEY (sales_order_id) REFERENCES sales_orders (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_payments_distributor FOREIGN KEY (distributor_id) REFERENCES distributors (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_payments_account FOREIGN KEY (financial_account_id) REFERENCES financial_accounts (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_payments_reversed_by FOREIGN KEY (reversed_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_payments_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_payments_target CHECK (sales_order_id IS NOT NULL OR distributor_id IS NOT NULL),
    CONSTRAINT chk_payments_amount CHECK (amount > 0),
    CONSTRAINT chk_payments_cash CHECK (
        (amount_tendered IS NULL AND change_due IS NULL)
        OR (payment_method = 'cash' AND amount_tendered >= amount AND change_due = amount_tendered - amount)
    ),
    CONSTRAINT chk_payments_reference CHECK (payment_method = 'cash' OR reference_no IS NOT NULL),
    CONSTRAINT chk_payments_reversed CHECK (
        status = 'posted'
        OR (reversed_by IS NOT NULL AND reversed_at IS NOT NULL AND reversal_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Money received: POS payments and distributor payments on account.';
