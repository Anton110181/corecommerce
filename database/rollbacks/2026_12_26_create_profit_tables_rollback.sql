-- Deletes all purchase costs, expenses and dates of shipment and return. This data cannot be restored.

DROP TABLE IF EXISTS `variant_costs`;
DROP TABLE IF EXISTS `order_item_costs`;
DROP TABLE IF EXISTS `expenses`;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'sold_at') > 0,
  'ALTER TABLE `orders` DROP COLUMN `sold_at`', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'returned_at') > 0,
  'ALTER TABLE `orders` DROP COLUMN `returned_at`', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'unit_cost') > 0,
  'ALTER TABLE `stock_movements` DROP COLUMN `unit_cost`, DROP COLUMN `cost_currency`', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'currency_switches' AND COLUMN_NAME = 'report_rate') > 0,
  'ALTER TABLE `currency_switches` DROP COLUMN `report_rate`', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
