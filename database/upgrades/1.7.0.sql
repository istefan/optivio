-- =============================================================================
-- OptiVio — Upgrade 1.6.0 -> 1.7.0 (integrare aplicații PHP / TerenPRO)
-- @author Stefan Iftimie, founder Ahoi Digital SRL <https://www.ahoi.ro/>
-- Se aplică AUTOMAT la primul request după deploy (Core/Migrator).
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE `sites`
	MODIFY `cms` ENUM('wordpress','other','php_app') NOT NULL DEFAULT 'wordpress';

ALTER TABLE `sites`
	ADD COLUMN `app_name` VARCHAR(40) NULL AFTER `has_gravity_forms`;

ALTER TABLE `sites`
	ADD COLUMN `app_version` VARCHAR(20) NULL AFTER `app_name`;

ALTER TABLE `sites`
	ADD COLUMN `php_version` VARCHAR(20) NULL AFTER `app_version`;

ALTER TABLE `sites`
	ADD COLUMN `db_version` INT UNSIGNED NULL AFTER `php_version`;

ALTER TABLE `sites`
	ADD COLUMN `sync_state` JSON NULL AFTER `db_version`;

ALTER TABLE `phone_clicks`
	ADD COLUMN `gbraid` VARCHAR(255) NULL AFTER `gclid`;

ALTER TABLE `phone_clicks`
	ADD COLUMN `wbraid` VARCHAR(255) NULL AFTER `gbraid`;

ALTER TABLE `phone_clicks`
	ADD COLUMN `visitor_id` CHAR(36) CHARACTER SET ascii NULL AFTER `ip_hash`;

ALTER TABLE `phone_clicks`
	ADD KEY `idx_pc_visitor` (`site_id`, `visitor_id`);

ALTER TABLE `form_entries`
	ADD COLUMN `gbraid` VARCHAR(255) NULL AFTER `gclid`;

ALTER TABLE `form_entries`
	ADD COLUMN `wbraid` VARCHAR(255) NULL AFTER `gbraid`;

ALTER TABLE `form_entries`
	ADD COLUMN `utm_content` VARCHAR(190) NULL AFTER `utm_term`;

ALTER TABLE `calls`
	ADD COLUMN `app_lead_id` BIGINT UNSIGNED NULL COMMENT 'Oglindă pentru solicitarea sincronizată din aplicația conectată' AFTER `import_batch_id`;

ALTER TABLE `calls`
	ADD UNIQUE KEY `uq_calls_app_lead` (`app_lead_id`);

-- -----------------------------------------------------------------------------
-- 13. Integrare aplicații PHP / TerenPRO (solicitări, lucrări, contracte)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `app_leads` (
	`id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	`site_id`            INT UNSIGNED NOT NULL,
	`business_id`        INT UNSIGNED NOT NULL,
	`entity_key`         VARCHAR(120) NOT NULL,
	`version`            BIGINT UNSIGNED NOT NULL,
	`last_event_uuid`    CHAR(36) CHARACTER SET ascii NOT NULL,
	`external_id`        BIGINT UNSIGNED NOT NULL,
	`deleted`            TINYINT(1) NOT NULL DEFAULT 0,
	`created_at`         DATETIME NOT NULL,
	`received_at`        DATETIME NOT NULL,
	`decided_at`         DATETIME NULL,
	`callback_at`        DATETIME NULL,
	`contact_channel`    ENUM('phone','form','email','whatsapp','app') NOT NULL,
	`source_code`        VARCHAR(100) NULL,
	`source_label`       VARCHAR(190) NULL,
	`status`             ENUM('new','callback','scheduled','refused','closed') NOT NULL,
	`outcome`            ENUM('accepted','rejected_capacity','rejected_area','rejected_job_type','rejected_price','missed','spam','other') NULL,
	`outcome_code`       VARCHAR(100) NULL,
	`outcome_label`      VARCHAR(190) NULL,
	`trade_code`         VARCHAR(100) NULL,
	`trade_label`        VARCHAR(190) NULL,
	`capability_code`    VARCHAR(100) NULL,
	`capability_label`   VARCHAR(190) NULL,
	`intervention_code`  VARCHAR(100) NULL,
	`intervention_label` VARCHAR(190) NULL,
	`priority_code`      VARCHAR(40) NULL,
	`priority_label`     VARCHAR(100) NULL,
	`locality`           VARCHAR(100) NULL,
	`county`             VARCHAR(64) NULL,
	`client_key`         VARCHAR(120) NULL,
	`returning_client`   TINYINT(1) NOT NULL DEFAULT 0,
	`phone_hmac`         CHAR(64) CHARACTER SET ascii NULL,
	`email_hmac`         CHAR(64) CHARACTER SET ascii NULL,
	`gclid`              VARCHAR(255) NULL,
	`gbraid`             VARCHAR(255) NULL,
	`wbraid`             VARCHAR(255) NULL,
	`utm_source`         VARCHAR(120) NULL,
	`utm_medium`         VARCHAR(120) NULL,
	`utm_campaign`       VARCHAR(190) NULL,
	`utm_term`           VARCHAR(190) NULL,
	`utm_content`        VARCHAR(190) NULL,
	`referrer`           VARCHAR(500) NULL,
	`landing_page`       VARCHAR(500) NULL,
	`visitor_id`         CHAR(36) CHARACTER SET ascii NULL,
	`channel`            ENUM('google_ads','organic','gbp','social','referral','direct','email','other') NOT NULL DEFAULT 'other',
	`phone_click_id`     BIGINT UNSIGNED NULL,
	`form_entry_id`      BIGINT UNSIGNED NULL,
	`ads_campaign_id`    BIGINT UNSIGNED NULL,
	`match_method`       ENUM('attribution','visitor_id','phone_click_window','contact_hash','client_history','none') NOT NULL DEFAULT 'none',
	`match_confidence`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
	`call_id`            BIGINT UNSIGNED NULL COMMENT 'Rândul oglindă din calls (contact_channel = phone)',
	`updated_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `uq_al_key` (`site_id`, `entity_key`),
	KEY `idx_al_business_time` (`business_id`, `received_at`),
	KEY `idx_al_outcome` (`business_id`, `outcome`, `received_at`),
	KEY `idx_al_campaign` (`ads_campaign_id`, `received_at`),
	KEY `idx_al_phone` (`business_id`, `phone_hmac`),
	KEY `idx_al_email` (`business_id`, `email_hmac`),
	KEY `idx_al_client` (`business_id`, `client_key`),
	KEY `idx_al_gclid` (`gclid`(64)),
	CONSTRAINT `fk_app_leads_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE,
	CONSTRAINT `fk_app_leads_business` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `app_jobs` (
	`id`                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	`site_id`                INT UNSIGNED NOT NULL,
	`business_id`            INT UNSIGNED NOT NULL,
	`entity_key`             VARCHAR(120) NOT NULL,
	`version`                BIGINT UNSIGNED NOT NULL,
	`last_event_uuid`        CHAR(36) CHARACTER SET ascii NOT NULL,
	`external_id`            BIGINT UNSIGNED NOT NULL,
	`deleted`                TINYINT(1) NOT NULL DEFAULT 0,
	`request_key`            VARCHAR(120) NULL,
	`lead_id`                BIGINT UNSIGNED NULL,
	`parent_job_key`         VARCHAR(120) NULL,
	`contract_key`           VARCHAR(120) NULL,
	`client_key`             VARCHAR(120) NULL,
	`returning_client`       TINYINT(1) NOT NULL DEFAULT 0,
	`company_key`            VARCHAR(120) NULL,
	`status`                 ENUM('new','scheduled','en_route','on_site','completed','invoiced','collected','settled','cancelled') NOT NULL,
	`contact_channel`        ENUM('phone','form','email','whatsapp','app') NULL,
	`source_code`            VARCHAR(100) NULL,
	`source_label`           VARCHAR(190) NULL,
	`is_subscriber`          TINYINT(1) NOT NULL DEFAULT 0,
	`is_warranty`            TINYINT(1) NOT NULL DEFAULT 0,
	`warranty_paid_by_worker` TINYINT(1) NOT NULL DEFAULT 0,
	`worker_type`            VARCHAR(20) NULL,
	`trade_code`             VARCHAR(100) NULL,
	`trade_label`            VARCHAR(190) NULL,
	`intervention_code`      VARCHAR(100) NULL,
	`intervention_label`     VARCHAR(190) NULL,
	`priority_code`          VARCHAR(40) NULL,
	`locality`               VARCHAR(100) NULL,
	`county`                 VARCHAR(64) NULL,
	`created_at`             DATETIME NOT NULL,
	`scheduled_for`          DATETIME NULL,
	`started_at`             DATETIME NULL,
	`arrived_at`             DATETIME NULL,
	`finished_at`            DATETIME NULL,
	`invoiced_at`            DATETIME NULL,
	`collected_at`           DATETIME NULL,
	`settled_at`             DATETIME NULL,
	`cancelled_at`           DATETIME NULL,
	`duration_planned_min`   INT UNSIGNED NULL,
	`duration_actual_min`    INT UNSIGNED NULL,
	`currency`               CHAR(3) NOT NULL DEFAULT 'RON',
	`vat_included`           TINYINT(1) NOT NULL DEFAULT 1,
	`estimate_total`         DECIMAL(12,2) NULL,
	`revenue_labour`         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
	`revenue_materials`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
	`revenue_extra`          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
	`revenue_total`          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
	`cost_worker`            DECIMAL(12,2) NULL,
	`cost_materials`         DECIMAL(12,2) NULL,
	`margin`                 DECIMAL(12,2) NULL,
	`money_final`            TINYINT(1) NOT NULL DEFAULT 0,
	`invoice_issued`         TINYINT(1) NOT NULL DEFAULT 0,
	`invoice_storno`         TINYINT(1) NOT NULL DEFAULT 0,
	`invoice_external`       TINYINT(1) NOT NULL DEFAULT 0,
	`updated_at`             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `uq_aj_key` (`site_id`, `entity_key`),
	KEY `idx_aj_lead` (`lead_id`),
	KEY `idx_aj_request` (`site_id`, `request_key`),
	KEY `idx_aj_parent` (`site_id`, `parent_job_key`),
	KEY `idx_aj_business_status` (`business_id`, `status`, `collected_at`),
	CONSTRAINT `fk_app_jobs_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE,
	CONSTRAINT `fk_app_jobs_business` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `app_contracts` (
	`id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	`site_id`            INT UNSIGNED NOT NULL,
	`business_id`        INT UNSIGNED NOT NULL,
	`entity_key`         VARCHAR(120) NOT NULL,
	`version`            BIGINT UNSIGNED NOT NULL,
	`last_event_uuid`    CHAR(36) CHARACTER SET ascii NOT NULL,
	`external_id`        BIGINT UNSIGNED NOT NULL,
	`deleted`            TINYINT(1) NOT NULL DEFAULT 0,
	`client_key`         VARCHAR(120) NULL,
	`origin_request_key` VARCHAR(120) NULL,
	`company_key`        VARCHAR(120) NULL,
	`lead_id`            BIGINT UNSIGNED NULL,
	`status`             ENUM('active','suspended','ended') NOT NULL,
	`start_date`         DATE NULL,
	`end_date`           DATE NULL,
	`frequency_code`     VARCHAR(40) NULL,
	`frequency_label`    VARCHAR(100) NULL,
	`monthly_value`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
	`visit_cost`         DECIMAL(12,2) NULL,
	`visits_done`        INT UNSIGNED NOT NULL DEFAULT 0,
	`visit_costs_total`  DECIMAL(12,2) NULL,
	`currency`           CHAR(3) NOT NULL DEFAULT 'RON',
	`created_at`         DATETIME NULL,
	`updated_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `uq_ac_key` (`site_id`, `entity_key`),
	KEY `idx_ac_business_status` (`business_id`, `status`),
	KEY `idx_ac_lead` (`lead_id`),
	CONSTRAINT `fk_app_contracts_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE,
	CONSTRAINT `fk_app_contracts_business` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `app_event_receipts` (
	`site_id`     INT UNSIGNED NOT NULL,
	`event_uuid`  CHAR(36) CHARACTER SET ascii NOT NULL,
	`received_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`site_id`, `event_uuid`),
	KEY `idx_aer_time` (`received_at`),
	CONSTRAINT `fk_app_receipts_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schema_migrations` (`version`, `notes`) VALUES ('1.7.0', 'Integrare aplicații PHP / TerenPRO (php_app, lead/job/contract upsert, backfill, corelare)');
