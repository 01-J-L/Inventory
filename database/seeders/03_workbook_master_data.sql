-- =====================================================================
-- Seeder 03: master data taken from the Naturganic Corpo workbook
-- =====================================================================
-- Source: NATURGANIC_CORPO_SALESofficial_5.xlsx, sheet "REGISTER THE ITEM"
--   column B (Name)             -> products, in workbook row order
--   column A (DISTRIBUTOR NAME) -> distributors
--
-- Nothing is invented. The workbook has no cost price, retail price, unit,
-- category, barcode or stock for any product, so those stay empty and every
-- product is 'draft' (cannot be sold) until the business supplies them (Q5).
-- SKUs NGC-0001..0013 are generated (Q5 default) because the workbook has none.
-- No suppliers are created: the workbook only says "Lance" and
-- "Other supplier" (Q4). Funds records are imported in Phase 10 once the
-- opening-balance date (Q7) and missing deposit dates (Q8) are known.
--
-- Safe to run more than once (existing rows are left unchanged).
-- =====================================================================

INSERT INTO products (sku, name, status, reorder_level) VALUES
('NGC-0001', 'WAKOUCHA BLACK TEA',          'draft', 10),
('NGC-0002', 'BLACK GARLIC CAPSULE',        'draft', 10),
('NGC-0003', 'FULVATEMAX (1 LITER)',        'draft', 10),
('NGC-0004', 'FULVATEMAX (500 ML)',         'draft', 10),
('NGC-0005', 'HUMIVET',                     'draft', 10),
('NGC-0006', 'BARAKO BOAR ODORANT (100ML)', 'draft', 10),
('NGC-0007', 'BARAKO BOAR ODORANT (300ML)', 'draft', 10),
('NGC-0008', 'WAGGIEWASH SHAMPOO',          'draft', 10),
('NGC-0009', 'V-comb',                      'draft', 10),
('NGC-0010', 'Wuji Fan',                    'draft', 10),
('NGC-0011', 'BARAKO BOAR ODORANT (30ML)',  'draft', 10),
('NGC-0012', 'TickFlea Remover',            'draft', 10),
('NGC-0013', '1L PET Bottles',              'draft', 10)
ON DUPLICATE KEY UPDATE id = id;

-- NATURGANIC is the company's own direct channel (Q1 default);
-- all four carry a running balance, as in the workbook's COMPANY FUNDS sheet (Q3 default).
INSERT INTO distributors (name, distributor_type, credit_allowed) VALUES
('LANCE',      'distributor', 1),
('LHEN',       'distributor', 1),
('MJ',         'distributor', 1),
('NATURGANIC', 'direct',      1)
ON DUPLICATE KEY UPDATE id = id;

-- One money account to start with (Q7 default). Its opening balance is
-- recorded later as a dated funds transaction, not typed in here.
INSERT INTO financial_accounts (name, account_type) VALUES
('Cash on Hand', 'cash')
ON DUPLICATE KEY UPDATE id = id;
