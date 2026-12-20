-- POST-RESTORE ALIGNMENT: bring restored (26-table pre-alignment) server schema
-- to the LOCAL final schema (29 tables, final vocabulary).
-- PRESERVES all relational data (people, education, experience, my_contacts,
-- revealed_contacts, leads, users, search_history, credit_transactions, etc.).
-- Only: CREATE 3 missing tables + ALTER existing kept tables to add final cols/enum.

SET FOREIGN_KEY_CHECKS = 0;

-- 1) CREATE missing tables (generated_messages, subscriptions, subscription_items)
CREATE TABLE `subscription_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `subscription_id` bigint unsigned NOT NULL,
  `stripe_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stripe_product` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stripe_price` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `meter_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quantity` int DEFAULT NULL,
  `meter_event_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `subscription_items_stripe_id_unique` (`stripe_id`),
  KEY `subscription_items_subscription_id_stripe_price_index` (`subscription_id`,`stripe_price`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `subscriptions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stripe_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stripe_status` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stripe_price` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quantity` int DEFAULT NULL,
  `trial_ends_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `subscriptions_stripe_id_unique` (`stripe_id`),
  KEY `subscriptions_user_id_stripe_status_index` (`user_id`,`stripe_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `generated_messages` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `contact_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `instruction` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `tone` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `length` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `personalization_mode` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `selected_context` json NOT NULL,
  `subject` text COLLATE utf8mb4_unicode_ci,
  `body` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `provider` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `model` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `credit_transaction_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `generated_messages_credit_transaction_id_foreign` (`credit_transaction_id`),
  KEY `generated_messages_user_id_contact_id_created_at_index` (`user_id`,`contact_id`,`created_at`),
  KEY `generated_messages_contact_id_foreign` (`contact_id`),
  CONSTRAINT `generated_messages_contact_id_foreign` FOREIGN KEY (`contact_id`) REFERENCES `people` (`id`) ON DELETE CASCADE,
  CONSTRAINT `generated_messages_credit_transaction_id_foreign` FOREIGN KEY (`credit_transaction_id`) REFERENCES `credit_transactions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `generated_messages_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) ALTER users to final (keeps data)
ALTER TABLE `users` CHANGE COLUMN `monthly_credits` `reveal_monthly_credits` INT NOT NULL DEFAULT 0;
ALTER TABLE `users` CHANGE COLUMN `topup_credits` `reveal_topup_credits` INT NOT NULL DEFAULT 0;
ALTER TABLE `users` ADD COLUMN `ai_gen_monthly_credits` INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE `users` ADD COLUMN `ai_gen_topup_credits` INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE `users` ADD COLUMN `ai_gen_last_reset_at` TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE `users` ADD COLUMN `stripe_id` VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE `users` ADD COLUMN `pm_type` VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE `users` ADD COLUMN `pm_last_four` VARCHAR(4) NULL DEFAULT NULL;
ALTER TABLE `users` ADD COLUMN `trial_ends_at` TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE `users` ADD INDEX `users_stripe_id_index` (`stripe_id`);

-- 3) ALTER subscription_plans to final (keeps data)
ALTER TABLE `subscription_plans` CHANGE COLUMN `monthly_credits` `reveal_monthly_credits` INT NOT NULL;
ALTER TABLE `subscription_plans` CHANGE COLUMN `search_limit` `monthly_search_limit` INT NOT NULL;
ALTER TABLE `subscription_plans` ADD COLUMN `code` VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE `subscription_plans` ADD COLUMN `daily_search_limit` INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE `subscription_plans` ADD COLUMN `max_results_per_query` INT UNSIGNED NOT NULL DEFAULT 30;
ALTER TABLE `subscription_plans` ADD COLUMN `ai_gen_limit` INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE `subscription_plans` ADD COLUMN `annual_price` DECIMAL(8,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `subscription_plans` ADD COLUMN `currency` VARCHAR(3) NOT NULL DEFAULT 'USD';
ALTER TABLE `subscription_plans` ADD COLUMN `stripe_monthly_price_id` VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE `subscription_plans` ADD COLUMN `stripe_annual_price_id` VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE `subscription_plans` ADD COLUMN `payment_gateway_required` TINYINT(1) NOT NULL DEFAULT 0;

-- 4) ALTER topup_packages to final
ALTER TABLE `topup_packages` ADD COLUMN `wallet` VARCHAR(255) NOT NULL DEFAULT 'reveal';
ALTER TABLE `topup_packages` ADD COLUMN `payment_gateway_required` TINYINT(1) NOT NULL DEFAULT 0;

-- 5) credit_transactions.type -> final 8 enum (preserves rows, only type changes)
ALTER TABLE `credit_transactions` MODIFY COLUMN `type` ENUM('monthly','topup','reveal_deduction','refund','reveal_monthly_credit','reveal_topup_credit','reveal_credit_deduction','reveal_credit_refund','ai_gen_monthly_credit','ai_gen_topup_credit','ai_gen_credit_deduction','ai_gen_credit_refund') NOT NULL;
UPDATE `credit_transactions` SET `type`='reveal_monthly_credit' WHERE `type`='monthly';
UPDATE `credit_transactions` SET `type`='reveal_topup_credit' WHERE `type`='topup';
UPDATE `credit_transactions` SET `type`='reveal_credit_deduction' WHERE `type`='reveal_deduction';
UPDATE `credit_transactions` SET `type`='reveal_credit_refund' WHERE `type`='refund';
ALTER TABLE `credit_transactions` MODIFY COLUMN `type` ENUM('reveal_monthly_credit','reveal_topup_credit','reveal_credit_deduction','reveal_credit_refund','ai_gen_monthly_credit','ai_gen_topup_credit','ai_gen_credit_deduction','ai_gen_credit_refund') NOT NULL;

-- 6) leads.created_at -> nullable
ALTER TABLE `leads` MODIFY COLUMN `created_at` TIMESTAMP NULL DEFAULT NULL;

-- 7) re-point users to Starter plan id=1 if orphaned (after plan recreate not needed here; kept plans)
UPDATE `users` SET `subscription_plan_id`=(SELECT MIN(id) FROM `subscription_plans` WHERE `slug`='starter') WHERE `subscription_plan_id` NOT IN (SELECT id FROM `subscription_plans`);

SET FOREIGN_KEY_CHECKS = 1;
