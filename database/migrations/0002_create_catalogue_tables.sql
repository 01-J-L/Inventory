-- =====================================================================
-- 0002  Catalogue: categories, suppliers, distributors, products
-- =====================================================================

CREATE TABLE product_categories (
    id              SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name            VARCHAR(80)  NOT NULL,
    description     VARCHAR(255) NULL,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_product_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Product groupings. Empty until the business names them (Q5).';

CREATE TABLE suppliers (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name            VARCHAR(150) NOT NULL,
    contact_person  VARCHAR(120) NULL,
    phone           VARCHAR(30)  NULL,
    email           VARCHAR(190) NULL,
    address         VARCHAR(255) NULL,
    notes           TEXT         NULL,
    status          ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_suppliers_name (name),
    KEY idx_suppliers_status (status),
    CONSTRAINT fk_suppliers_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who Naturganic buys stock from. Kept separate from distributors.';

CREATE TABLE distributors (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name            VARCHAR(150) NOT NULL,
    distributor_type ENUM('distributor','direct') NOT NULL DEFAULT 'distributor'
                    COMMENT 'direct = the company''s own channel (NATURGANIC in the workbook)',
    contact_person  VARCHAR(120) NULL,
    phone           VARCHAR(30)  NULL,
    email           VARCHAR(190) NULL,
    address         VARCHAR(255) NULL,
    credit_allowed  TINYINT(1)   NOT NULL DEFAULT 1 COMMENT 'May buy now and pay later (Q3)',
    notes           TEXT         NULL,
    status          ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_distributors_name (name),
    KEY idx_distributors_status (status),
    CONSTRAINT fk_distributors_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Customers who buy stock and carry a running balance.';

CREATE TABLE products (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sku             VARCHAR(40)  NOT NULL,
    barcode         VARCHAR(64)  NULL,
    name            VARCHAR(150) NOT NULL,
    description     TEXT         NULL,
    category_id     SMALLINT UNSIGNED NULL,
    supplier_id     INT UNSIGNED NULL COMMENT 'Usual supplier',
    unit            VARCHAR(20)  NULL COMMENT 'bottle, pack, piece ... (Q5)',
    cost_price      DECIMAL(14,2) NULL COMMENT 'Latest supplier cost per unit',
    avg_cost        DECIMAL(14,4) NOT NULL DEFAULT 0.0000 COMMENT 'Moving weighted average cost (Q6)',
    selling_price   DECIMAL(14,2) NULL COMMENT 'Retail price per unit',
    stock_qty       INT UNSIGNED NOT NULL DEFAULT 0
                    COMMENT 'Cache of SUM(inventory_movements.qty_change). Written only by the ledger trigger.',
    reorder_level   INT UNSIGNED NOT NULL DEFAULT 10 COMMENT 'Low-stock threshold (workbook used 10)',
    status          ENUM('draft','active','inactive') NOT NULL DEFAULT 'draft'
                    COMMENT 'draft = registered but not yet priced; cannot be sold',
    created_by      INT UNSIGNED NULL,
    updated_by      INT UNSIGNED NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_products_sku (sku),
    UNIQUE KEY uq_products_barcode (barcode),
    UNIQUE KEY uq_products_name (name),
    KEY idx_products_status (status),
    KEY idx_products_category (category_id),
    KEY idx_products_supplier (supplier_id),
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES product_categories (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_products_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_products_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_products_updated_by FOREIGN KEY (updated_by) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_products_cost CHECK (cost_price IS NULL OR cost_price >= 0),
    CONSTRAINT chk_products_avg_cost CHECK (avg_cost >= 0),
    CONSTRAINT chk_products_price CHECK (selling_price IS NULL OR selling_price >= 0),
    CONSTRAINT chk_products_sellable CHECK (
        status <> 'active'
        OR (selling_price IS NOT NULL AND cost_price IS NOT NULL AND unit IS NOT NULL)
    ),
    CONSTRAINT chk_products_sku CHECK (CHAR_LENGTH(TRIM(sku)) > 0),
    CONSTRAINT chk_products_name CHECK (CHAR_LENGTH(TRIM(name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Items for sale. A product can only be active once it has cost, price and unit.';
