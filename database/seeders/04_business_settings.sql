-- =====================================================================
-- 04  KMB's own business identity. Shared defaults live in system_settings;
--     values a business saves (Settings page) override them for that business only.
-- =====================================================================
-- Safe to run again: existing values (changed by an Admin) are kept.
-- KMB never inherits MAIN's name, address, TIN or receipt text, and numbers
-- its documents with its own prefixes.
-- =====================================================================

INSERT IGNORE INTO business_settings (business_id, setting_key, setting_value)
SELECT 2, s.setting_key, v.val FROM system_settings s JOIN (
              SELECT 'company.name' AS k, 'KMB' AS val
    UNION ALL SELECT 'company.address', ''
    UNION ALL SELECT 'company.phone', ''
    UNION ALL SELECT 'company.email', ''
    UNION ALL SELECT 'company.tin', ''
    UNION ALL SELECT 'receipt.header', ''
    UNION ALL SELECT 'receipt.footer', 'Thank you!'
    UNION ALL SELECT 'sales.order_prefix', 'KSO'
    UNION ALL SELECT 'sales.purchase_prefix', 'KPO'
    UNION ALL SELECT 'inventory.sku_prefix', 'KMB-'
) v ON v.k = s.setting_key;
