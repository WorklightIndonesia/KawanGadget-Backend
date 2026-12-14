-- 001_init: full schema for Kawan Gadget API.
-- Rules: InnoDB + utf8mb4_unicode_ci, money BIGINT (rupiah), points INT, all DATETIME in UTC.
-- Re-runnable (IF NOT EXISTS). Ordered by FK dependency, no FK cycles.
-- schema_migrations is created by scripts/migrate.php, not here.

-- ============ Staff ============

CREATE TABLE IF NOT EXISTS staff (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username        VARCHAR(64)  NOT NULL,
  name            VARCHAR(100) NOT NULL,
  password_hash   VARCHAR(255) NOT NULL,
  role            ENUM('admin','kasir') NOT NULL,
  status          ENUM('active','disabled') NOT NULL DEFAULT 'active',
  last_login_at   DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_staff_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============ Catalog (draft/working tables) ============

CREATE TABLE IF NOT EXISTS brands (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(100) NOT NULL,
  slug        VARCHAR(120) NOT NULL,
  logo_path   VARCHAR(255) NULL,
  sort        INT NOT NULL DEFAULT 0,
  status      ENUM('active','hidden') NOT NULL DEFAULT 'active',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_brands_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  parent_id     INT UNSIGNED NULL,
  name          VARCHAR(100) NOT NULL,
  slug          VARCHAR(120) NOT NULL,
  reward_class  ENUM('device','accessory') NOT NULL,
  sort          INT NOT NULL DEFAULT 0,
  status        ENUM('active','hidden') NOT NULL DEFAULT 'active',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_slug (slug),
  KEY ix_categories_parent (parent_id),
  CONSTRAINT fk_categories_parent FOREIGN KEY (parent_id) REFERENCES categories (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  brand_id     INT UNSIGNED NULL,
  category_id  INT UNSIGNED NOT NULL,
  name         VARCHAR(200) NOT NULL,
  slug         VARCHAR(191) NOT NULL,
  description  TEXT NULL,
  specs_json   JSON NULL,
  status       ENUM('draft','active','hidden','archived') NOT NULL DEFAULT 'draft',
  sort         INT NOT NULL DEFAULT 0,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_slug (slug),
  KEY ix_products_brand (brand_id),
  KEY ix_products_category (category_id),
  KEY ix_products_status (status),
  CONSTRAINT fk_products_brand FOREIGN KEY (brand_id) REFERENCES brands (id) ON DELETE SET NULL,
  CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_attributes (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id   INT UNSIGNED NOT NULL,
  name         VARCHAR(50)  NOT NULL,
  label        VARCHAR(100) NOT NULL,
  values_json  JSON NOT NULL,
  sort         INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_product_attributes (product_id, name),
  CONSTRAINT fk_product_attributes_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS variants (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id    INT UNSIGNED NOT NULL,
  sku           VARCHAR(64)  NOT NULL,
  attrs_json    JSON NOT NULL,
  attrs_key     VARCHAR(191) NOT NULL,
  swatch_hex    CHAR(7) NULL,
  srp           BIGINT NULL,
  price         BIGINT NOT NULL,
  member_price  BIGINT NULL,
  status        ENUM('active','hidden','discontinued') NOT NULL DEFAULT 'active',
  sort          INT NOT NULL DEFAULT 0,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_variants_sku (sku),
  UNIQUE KEY uq_variants_attrs (product_id, attrs_key),
  CONSTRAINT fk_variants_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS media (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  path                 VARCHAR(191) NOT NULL,
  mime                 VARCHAR(50)  NOT NULL,
  width                INT UNSIGNED NULL,
  height               INT UNSIGNED NULL,
  size_bytes           INT UNSIGNED NOT NULL,
  alt                  VARCHAR(200) NULL,
  product_id           INT UNSIGNED NULL,
  variant_id           INT UNSIGNED NULL,
  sort                 INT NOT NULL DEFAULT 0,
  is_fallback          TINYINT(1) NOT NULL DEFAULT 0,
  uploaded_by_staff_id INT UNSIGNED NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_media_path (path),
  KEY ix_media_product (product_id, sort),
  KEY ix_media_variant (variant_id),
  CONSTRAINT fk_media_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL,
  CONSTRAINT fk_media_variant FOREIGN KEY (variant_id) REFERENCES variants (id) ON DELETE SET NULL,
  CONSTRAINT fk_media_staff FOREIGN KEY (uploaded_by_staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============ Members & access ============

CREATE TABLE IF NOT EXISTS members (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  member_no           CHAR(8) NULL,                       -- KG###### (set right after insert)
  name                VARCHAR(100) NOT NULL,
  phone               VARCHAR(20)  NOT NULL,              -- normalized 62...
  phone_verified_at   DATETIME NULL,
  birth_date          DATE NULL,
  pin_hash            VARCHAR(255) NULL,                  -- password_hash, legacy web hashes accepted
  barcode_token       CHAR(24) NOT NULL,
  barcode_rotated_at  DATETIME NULL,
  points_balance      INT NOT NULL DEFAULT 0,             -- cache of SUM(points_ledger.points)
  stamps              INT NOT NULL DEFAULT 0,
  status              ENUM('active','blocked','merged') NOT NULL DEFAULT 'active',
  merged_into_id      BIGINT UNSIGNED NULL,
  fail_count          INT NOT NULL DEFAULT 0,
  locked_until        DATETIME NULL,
  deleted_at          DATETIME NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_members_member_no (member_no),
  UNIQUE KEY uq_members_phone (phone),
  UNIQUE KEY uq_members_barcode (barcode_token),
  KEY ix_members_status (status),
  CONSTRAINT fk_members_merged_into FOREIGN KEY (merged_into_id) REFERENCES members (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_legacy_ids (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  member_id   BIGINT UNSIGNED NOT NULL,
  source      VARCHAR(20)  NOT NULL,                      -- web | supabase
  legacy_id   VARCHAR(100) NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_member_legacy (source, legacy_id),
  KEY ix_member_legacy_member (member_id),
  CONSTRAINT fk_member_legacy_member FOREIGN KEY (member_id) REFERENCES members (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS favorites (
  member_id   BIGINT UNSIGNED NOT NULL,
  product_id  INT UNSIGNED NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (member_id, product_id),
  KEY ix_favorites_product (product_id),
  CONSTRAINT fk_favorites_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE,
  CONSTRAINT fk_favorites_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  token_hash    CHAR(64) NOT NULL,                        -- sha256(raw token); raw token never stored
  subject_type  ENUM('member','staff') NOT NULL,
  member_id     BIGINT UNSIGNED NULL,
  staff_id      INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL,
  last_used_at  DATETIME NOT NULL,
  expires_at    DATETIME NOT NULL,
  ip            VARCHAR(45)  NULL,
  user_agent    VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sessions_token (token_hash),
  KEY ix_sessions_member (member_id),
  KEY ix_sessions_staff (staff_id),
  KEY ix_sessions_expires (expires_at),
  CONSTRAINT fk_sessions_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE,
  CONSTRAINT fk_sessions_staff FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS otp_codes (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  phone        VARCHAR(20) NOT NULL,
  purpose      ENUM('register','reset_pin') NOT NULL,
  code_hash    VARCHAR(255) NOT NULL,
  attempts     INT NOT NULL DEFAULT 0,
  expires_at   DATETIME NOT NULL,
  consumed_at  DATETIME NULL,
  ip           VARCHAR(45) NULL,
  created_at   DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_otp_phone (phone, purpose, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket        VARCHAR(191) NOT NULL,                    -- e.g. staff_login:{username}, otp:{phone}
  hits          INT NOT NULL DEFAULT 0,
  window_start  DATETIME NOT NULL,
  PRIMARY KEY (bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_type  ENUM('system','staff','member','cron') NOT NULL,
  actor_id    BIGINT UNSIGNED NULL,
  action      VARCHAR(64) NOT NULL,
  entity      VARCHAR(64) NULL,
  entity_id   VARCHAR(64) NULL,
  data_json   JSON NULL,
  request_id  VARCHAR(64) NULL,
  ip          VARCHAR(45) NULL,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_audit_entity (entity, entity_id),
  KEY ix_audit_actor (actor_type, actor_id),
  KEY ix_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============ CMS (draft/working tables) ============

CREATE TABLE IF NOT EXISTS banners (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  placement       VARCHAR(32)  NOT NULL DEFAULT 'home_hero',
  title           VARCHAR(200) NULL,
  subtitle        VARCHAR(300) NULL,
  image_media_id  INT UNSIGNED NULL,
  link_url        VARCHAR(500) NULL,
  starts_at       DATETIME NULL,
  ends_at         DATETIME NULL,
  sort            INT NOT NULL DEFAULT 0,
  status          ENUM('draft','active','hidden') NOT NULL DEFAULT 'draft',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_banners_placement (placement, status, sort),
  CONSTRAINT fk_banners_media FOREIGN KEY (image_media_id) REFERENCES media (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS collections (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug         VARCHAR(120) NOT NULL,
  title        VARCHAR(200) NOT NULL,
  description  VARCHAR(500) NULL,
  sort         INT NOT NULL DEFAULT 0,
  status       ENUM('draft','active','hidden') NOT NULL DEFAULT 'draft',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_collections_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS collection_items (
  collection_id  INT UNSIGNED NOT NULL,
  product_id     INT UNSIGNED NOT NULL,
  sort           INT NOT NULL DEFAULT 0,
  PRIMARY KEY (collection_id, product_id),
  KEY ix_collection_items_product (product_id),
  CONSTRAINT fk_collection_items_collection FOREIGN KEY (collection_id) REFERENCES collections (id) ON DELETE CASCADE,
  CONSTRAINT fk_collection_items_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tips (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug            VARCHAR(191) NOT NULL,
  title           VARCHAR(200) NOT NULL,
  excerpt         VARCHAR(500) NULL,
  body            MEDIUMTEXT NULL,
  cover_media_id  INT UNSIGNED NULL,
  status          ENUM('draft','published','hidden') NOT NULL DEFAULT 'draft',
  published_at    DATETIME NULL,
  sort            INT NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tips_slug (slug),
  CONSTRAINT fk_tips_media FOREIGN KEY (cover_media_id) REFERENCES media (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_content (
  content_key          VARCHAR(100) NOT NULL,
  value_json           JSON NOT NULL,
  updated_by_staff_id  INT UNSIGNED NULL,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (content_key),
  CONSTRAINT fk_site_content_staff FOREIGN KEY (updated_by_staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  setting_key          VARCHAR(100) NOT NULL,
  value_json           JSON NOT NULL,
  updated_by_staff_id  INT UNSIGNED NULL,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key),
  CONSTRAINT fk_settings_staff FOREIGN KEY (updated_by_staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Public endpoints read ONLY from here. Current = highest version per channel.
-- Rollback publishes a new version carrying an older payload, so ETag always changes.
CREATE TABLE IF NOT EXISTS published_snapshots (
  id                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  channel                ENUM('home','catalog','site') NOT NULL,
  version                INT UNSIGNED NOT NULL,
  payload                LONGTEXT NOT NULL,                -- pre-encoded JSON, served as-is
  rolled_back_from       INT UNSIGNED NULL,
  published_by_staff_id  INT UNSIGNED NULL,
  created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_snapshots_channel_version (channel, version),
  CONSTRAINT fk_snapshots_staff FOREIGN KEY (published_by_staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============ Points ============

-- Versioned, append-only. Active rule = highest version with effective_from <= now.
-- Rates are integer permille (1000 = 1.0x) so earn math stays integer:
-- points = intdiv(net_amount * rate_permille, 1000 * rupiah_per_point)
CREATE TABLE IF NOT EXISTS point_rules (
  id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  version                 INT UNSIGNED NOT NULL,
  rupiah_per_point        INT UNSIGNED NOT NULL,
  rate_device_permille    INT UNSIGNED NOT NULL,
  rate_accessory_permille INT UNSIGNED NOT NULL,
  min_redeem           INT NOT NULL DEFAULT 0,
  max_balance          INT NULL,
  expiry_months        INT NULL,
  effective_from       DATETIME NOT NULL,
  notes                VARCHAR(255) NULL,
  created_by_staff_id  INT UNSIGNED NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_point_rules_version (version),
  CONSTRAINT fk_point_rules_staff FOREIGN KEY (created_by_staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rewards (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name            VARCHAR(200) NOT NULL,
  description     VARCHAR(1000) NULL,
  image_media_id  INT UNSIGNED NULL,
  points_cost     INT UNSIGNED NOT NULL,
  stock           INT NULL,                                -- NULL = unlimited
  status          ENUM('active','hidden') NOT NULL DEFAULT 'active',
  starts_at       DATETIME NULL,
  ends_at         DATETIME NULL,
  sort            INT NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_rewards_media FOREIGN KEY (image_media_id) REFERENCES media (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS redemptions (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  member_id        BIGINT UNSIGNED NOT NULL,
  reward_id        INT UNSIGNED NOT NULL,
  points           INT UNSIGNED NOT NULL,                  -- cost charged (positive)
  idempotency_key  VARCHAR(100) NOT NULL,
  staff_id         INT UNSIGNED NULL,
  status           ENUM('completed','cancelled') NOT NULL DEFAULT 'completed',
  created_at       DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_redemptions_idem (idempotency_key),
  KEY ix_redemptions_member (member_id, created_at),
  CONSTRAINT fk_redemptions_member FOREIGN KEY (member_id) REFERENCES members (id),
  CONSTRAINT fk_redemptions_reward FOREIGN KEY (reward_id) REFERENCES rewards (id),
  CONSTRAINT fk_redemptions_staff FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============ Sales (Accurate + manual) ============

CREATE TABLE IF NOT EXISTS external_customer_map (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source                VARCHAR(20)  NOT NULL DEFAULT 'accurate',
  external_customer_id  VARCHAR(100) NOT NULL,
  member_id             BIGINT UNSIGNED NOT NULL,
  created_by_staff_id   INT UNSIGNED NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_external_customer (source, external_customer_id),
  KEY ix_external_customer_member (member_id),
  CONSTRAINT fk_external_customer_member FOREIGN KEY (member_id) REFERENCES members (id),
  CONSTRAINT fk_external_customer_staff FOREIGN KEY (created_by_staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sales_transactions (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source                ENUM('accurate','manual') NOT NULL,
  external_id           VARCHAR(100) NOT NULL,             -- invoice no / nota no / retur no
  type                  ENUM('sale','return') NOT NULL DEFAULT 'sale',
  return_of_id          BIGINT UNSIGNED NULL,
  member_id             BIGINT UNSIGNED NULL,
  external_customer_id  VARCHAR(100) NULL,
  customer_phone        VARCHAR(20) NULL,
  transaction_at        DATETIME NOT NULL,
  total_amount          BIGINT NOT NULL DEFAULT 0,
  payment_status        ENUM('paid','partial','unpaid','void') NOT NULL DEFAULT 'paid',
  points_status         ENUM('pending','awarded','needs_member','review','void','none') NOT NULL DEFAULT 'pending',
  staff_id              INT UNSIGNED NULL,                 -- manual entry by kasir
  raw_json              JSON NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sales_source_external (source, type, external_id),
  KEY ix_sales_member (member_id),
  KEY ix_sales_points_status (points_status),
  KEY ix_sales_transaction_at (transaction_at),
  CONSTRAINT fk_sales_return_of FOREIGN KEY (return_of_id) REFERENCES sales_transactions (id),
  CONSTRAINT fk_sales_member FOREIGN KEY (member_id) REFERENCES members (id),
  CONSTRAINT fk_sales_staff FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sales_items (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id   BIGINT UNSIGNED NOT NULL,
  line_no          INT UNSIGNED NOT NULL,
  sku              VARCHAR(64) NULL,
  variant_id       INT UNSIGNED NULL,                      -- NULL = unknown SKU
  product_name     VARCHAR(255) NULL,
  qty              INT NOT NULL,
  net_amount       BIGINT NOT NULL,                        -- after discount, rupiah
  reward_class     ENUM('device','accessory') NULL,        -- resolved at earn time
  returns_item_id  BIGINT UNSIGNED NULL,                   -- for return lines: original sale line
  PRIMARY KEY (id),
  UNIQUE KEY uq_sales_items_line (transaction_id, line_no),
  KEY ix_sales_items_sku (sku),
  KEY ix_sales_items_returns (returns_item_id),
  CONSTRAINT fk_sales_items_tx FOREIGN KEY (transaction_id) REFERENCES sales_transactions (id) ON DELETE CASCADE,
  CONSTRAINT fk_sales_items_variant FOREIGN KEY (variant_id) REFERENCES variants (id) ON DELETE SET NULL,
  CONSTRAINT fk_sales_items_returns FOREIGN KEY (returns_item_id) REFERENCES sales_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Balance = SUM(points). event_key formats:
-- earn:accurate:{invoice}:{line} | earn:manual:{nota}:{line} | redeem:{idempotency_key}
-- reversal:{entry_id}:{retur} | expiry:{yyyy-mm-dd}:{member_id} | opening:{batch}:{member_id} | adjust:{uuid}
CREATE TABLE IF NOT EXISTS points_ledger (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  member_id          BIGINT UNSIGNED NOT NULL,
  type               ENUM('earn','redeem','reversal','expiry','opening','adjust') NOT NULL,
  points             INT NOT NULL,                         -- signed
  event_key          VARCHAR(191) NOT NULL,
  rule_version       INT UNSIGNED NULL,
  sales_item_id      BIGINT UNSIGNED NULL,
  redemption_id      BIGINT UNSIGNED NULL,
  reverses_entry_id  BIGINT UNSIGNED NULL,
  expires_at         DATETIME NULL,                        -- earn/opening only
  note               VARCHAR(255) NULL,
  staff_id           INT UNSIGNED NULL,
  created_at         DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_points_event (event_key),
  KEY ix_points_member (member_id, created_at),
  KEY ix_points_expiry (type, expires_at),
  KEY ix_points_sales_item (sales_item_id),
  KEY ix_points_redemption (redemption_id),
  KEY ix_points_reverses (reverses_entry_id),
  CONSTRAINT fk_points_member FOREIGN KEY (member_id) REFERENCES members (id),
  CONSTRAINT fk_points_sales_item FOREIGN KEY (sales_item_id) REFERENCES sales_items (id),
  CONSTRAINT fk_points_redemption FOREIGN KEY (redemption_id) REFERENCES redemptions (id),
  CONSTRAINT fk_points_reverses FOREIGN KEY (reverses_entry_id) REFERENCES points_ledger (id),
  CONSTRAINT fk_points_staff FOREIGN KEY (staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS legacy_point_history (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  member_id    BIGINT UNSIGNED NOT NULL,
  source       VARCHAR(20)  NOT NULL,
  legacy_ref   VARCHAR(100) NOT NULL,
  points       INT NOT NULL,
  description  VARCHAR(255) NULL,
  occurred_at  DATETIME NULL,
  raw_json     JSON NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_legacy_points (source, legacy_ref),
  KEY ix_legacy_points_member (member_id),
  CONSTRAINT fk_legacy_points_member FOREIGN KEY (member_id) REFERENCES members (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_devices (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  member_id             BIGINT UNSIGNED NOT NULL,
  product_id            INT UNSIGNED NULL,
  variant_id            INT UNSIGNED NULL,
  device_name           VARCHAR(200) NOT NULL,
  serial_number         VARCHAR(64) NULL,                  -- IMEI / SN
  purchased_at          DATE NULL,
  warranty_until        DATE NULL,
  sales_transaction_id  BIGINT UNSIGNED NULL,
  notes                 VARCHAR(500) NULL,
  created_by_staff_id   INT UNSIGNED NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_member_devices_member (member_id),
  CONSTRAINT fk_member_devices_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE,
  CONSTRAINT fk_member_devices_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL,
  CONSTRAINT fk_member_devices_variant FOREIGN KEY (variant_id) REFERENCES variants (id) ON DELETE SET NULL,
  CONSTRAINT fk_member_devices_tx FOREIGN KEY (sales_transaction_id) REFERENCES sales_transactions (id) ON DELETE SET NULL,
  CONSTRAINT fk_member_devices_staff FOREIGN KEY (created_by_staff_id) REFERENCES staff (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sync_state (
  name             VARCHAR(64) NOT NULL,                   -- e.g. accurate_sales
  cursor_value     VARCHAR(255) NULL,
  last_run_at      DATETIME NULL,
  last_success_at  DATETIME NULL,
  last_error       TEXT NULL,
  stats_json       JSON NULL,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
