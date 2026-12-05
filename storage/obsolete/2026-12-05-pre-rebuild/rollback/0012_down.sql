-- Rollback for 0012: stops recording price changes made directly in the database.
-- Keeps every history row (history is append-only by design); the extra 'database'
-- source value and the relaxed constraint stay, which older code simply never uses.
-- Back up first.   mysql -u root -p naturganic_pos < database/rollback/0012_down.sql
DROP TRIGGER IF EXISTS trg_products_price_history_au;
DELETE FROM schema_migrations WHERE migration = '0012_record_direct_price_changes';
