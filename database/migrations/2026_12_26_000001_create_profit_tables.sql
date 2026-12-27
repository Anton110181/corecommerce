-- Profit report: purchase cost of goods, date of shipment and return of an order, operating expenses.
-- Costs live in their own tables so that they can never reach the storefront, feeds or letters to buyers. No row = cost unknown.

CREATE TABLE IF NOT EXISTS `variant_costs` (
  `variant_id` bigint unsigned NOT NULL,
  `cost` decimal(16,4) NOT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`variant_id`),
  CONSTRAINT `variant_costs_variant_fk` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_item_costs` (
  `order_item_id` bigint unsigned NOT NULL,
  `unit_cost` decimal(16,4) NOT NULL,
  `currency` char(3) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`order_item_id`),
  CONSTRAINT `order_item_costs_item_fk` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `expenses` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `spent_on` date NOT NULL,
  `category` varchar(100) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `comment` varchar(255) DEFAULT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `expenses_spent_on_index` (`spent_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'sold_at') = 0,
  'ALTER TABLE `orders` ADD COLUMN `sold_at` timestamp NULL DEFAULT NULL AFTER `locale`, ADD KEY `orders_sold_at_index` (`sold_at`)', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'returned_at') = 0,
  'ALTER TABLE `orders` ADD COLUMN `returned_at` timestamp NULL DEFAULT NULL AFTER `sold_at`, ADD KEY `orders_returned_at_index` (`returned_at`)', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'unit_cost') = 0,
  'ALTER TABLE `stock_movements` ADD COLUMN `unit_cost` decimal(16,4) DEFAULT NULL AFTER `reserved_after`, ADD COLUMN `cost_currency` char(3) DEFAULT NULL AFTER `unit_cost`', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'currency_switches' AND COLUMN_NAME = 'report_rate') = 0,
  'ALTER TABLE `currency_switches` ADD COLUMN `report_rate` decimal(24,8) DEFAULT NULL AFTER `rate`', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Orders that left the warehouse before this update: the date comes from the stock journal, without it from the order itself.
UPDATE `orders` o SET o.sold_at = COALESCE((SELECT MIN(m.created_at) FROM `stock_movements` m WHERE m.reference = CONCAT('order:', o.id) AND m.type = 'sale'), o.created_at), o.updated_at = o.updated_at
WHERE o.sold_at IS NULL AND o.status IN ('shipped', 'delivered', 'completed');

UPDATE `orders` o SET o.sold_at = (SELECT MIN(m.created_at) FROM `stock_movements` m WHERE m.reference = CONCAT('order:', o.id) AND m.type = 'sale'), o.updated_at = o.updated_at
WHERE o.sold_at IS NULL AND o.status = 'returned';

UPDATE `orders` o SET o.returned_at = COALESCE((SELECT MAX(m.created_at) FROM `stock_movements` m WHERE m.reference = CONCAT('order:', o.id) AND m.type = 'receipt'), o.updated_at), o.updated_at = o.updated_at
WHERE o.returned_at IS NULL AND o.sold_at IS NOT NULL AND o.status = 'returned';
