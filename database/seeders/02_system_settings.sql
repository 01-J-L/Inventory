-- =====================================================================
-- Seeder 02: system settings (defaults)
-- =====================================================================
-- Safe to run more than once: an existing setting is never overwritten,
-- so values an Admin has changed are kept.
-- Values marked (Qn) are the Phase 0 defaults until that question is answered.
-- Empty values are facts the workbook does not contain; the Admin fills
-- them in under System Settings (Phase 12).
-- =====================================================================

INSERT INTO system_settings (setting_key, setting_value, value_type, setting_group, description) VALUES
('company.name',                 'Naturganic Corpo', 'string',  'company',   'Business name printed on receipts and reports'),
('company.address',              '',                 'string',  'company',   'Business address (not in the workbook; to be entered)'),
('company.phone',                '',                 'string',  'company',   'Contact number'),
('company.email',                '',                 'string',  'company',   'Contact email'),
('company.tin',                  '',                 'string',  'company',   'BIR Taxpayer Identification Number'),
('company.currency',             'PHP',              'string',  'company',   'ISO currency code'),
('company.currency_symbol',      '₱',                'string',  'company',   'Currency symbol'),
('company.timezone',             'Asia/Manila',      'string',  'company',   'Time zone used to display dates'),

('receipt.type',                 'acknowledgement',  'string',  'receipt',   'acknowledgement | sales_invoice (Q12: non-VAT acknowledgement receipt until confirmed)'),
('receipt.vat_registered',       '0',                'bool',    'receipt',   'Business is VAT-registered (Q12)'),
('receipt.header',               '',                 'string',  'receipt',   'Extra text printed under the business name'),
('receipt.footer',               'Thank you!',       'string',  'receipt',   'Text printed at the bottom of receipts'),
('receipt.paper_width_mm',       '80',               'int',     'receipt',   'Receipt printer paper width: 58 or 80'),

('inventory.default_reorder_level', '10',            'int',     'inventory', 'Low-stock threshold for new products (the workbook used 10)'),
('inventory.costing_method',     'weighted_average', 'string',  'inventory', 'weighted_average | latest_cost (Q6)'),
('inventory.sku_prefix',         'NGC-',             'string',  'inventory', 'Prefix for generated SKUs (Q5)'),

('sales.order_prefix',           'SO',               'string',  'sales',     'Sales order number prefix: SO-YYYYMMDD-####'),
('sales.purchase_prefix',        'PO',               'string',  'sales',     'Purchase number prefix: PO-YYYYMMDD-####'),
('sales.allow_credit',           '1',                'bool',    'sales',     'Distributors may buy on credit or pay partially (Q3)'),
('sales.walk_in_full_payment',   '1',                'bool',    'sales',     'Walk-in sales must be paid in full (Q1/Q3)'),
('sales.payment_methods',        '["cash","gcash","bank_transfer","cheque"]', 'json', 'sales', 'Accepted payment methods (Q3)'),
('sales.max_line_discount_pct',  '100',              'decimal', 'sales',     'Highest line discount as % of the line (Q10: no cap)'),
('sales.void_requires_reason',   '1',                'bool',    'sales',     'A reason must be typed to void a sale (Q11)'),
('finance.allow_negative_balance', '1',             'bool',    'sales',     'Money accounts may go below zero when paying out (expenses, supplier payments, transfers)'),

('security.login_max_attempts',  '5',                'int',     'security',  'Failed logins before a temporary lock'),
('security.lockout_minutes',     '15',               'int',     'security',  'Minutes an account stays locked'),
('security.ip_max_failures',     '20',               'int',     'security',  'Failed logins from one network address before it is blocked for the lockout period'),
('security.session_idle_minutes','30',               'int',     'security',  'Sign out after this many idle minutes'),
('security.password_min_length', '10',               'int',     'security',  'Minimum password length'),
('security.reset_link_minutes',  '30',               'int',     'security',  'Minutes a self-service password-reset link stays valid'),
('security.admin_reset_link_hours', '24',            'int',     'security',  'Hours an Admin-issued password-reset link stays valid')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
