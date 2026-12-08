-- Todas as datas do Plus são armazenadas em UTC.
CREATE TABLE IF NOT EXISTS plus_plans (
    id int unsigned NOT NULL AUTO_INCREMENT,
    code varchar(32) NOT NULL,
    name varchar(100) NOT NULL,
    duration_months smallint unsigned NOT NULL,
    price_cents int unsigned DEFAULT NULL,
    currency char(3) NOT NULL DEFAULT 'BRL',
    is_available tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY plus_plans_code_uq (code),
    CONSTRAINT plus_plans_duration_chk CHECK (duration_months > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plus_orders (
    id bigint unsigned NOT NULL AUTO_INCREMENT,
    user_id int NOT NULL,
    plan_id int unsigned NOT NULL,
    duration_months smallint unsigned NOT NULL,
    amount_cents int unsigned NOT NULL,
    currency char(3) NOT NULL,
    status enum('pending','approved','cancelled','refunded') NOT NULL,
    source varchar(32) NOT NULL,
    payment_reference varchar(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    created_at datetime NOT NULL,
    approved_at datetime DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY plus_orders_user_id_uq (user_id, id),
    UNIQUE KEY plus_orders_payment_uq (source, payment_reference),
    CONSTRAINT plus_orders_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT plus_orders_plan_fk FOREIGN KEY (plan_id) REFERENCES plus_plans (id),
    CONSTRAINT plus_orders_duration_chk CHECK (duration_months > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plus_periods (
    order_id bigint unsigned NOT NULL,
    user_id int NOT NULL,
    starts_at datetime NOT NULL,
    ends_at datetime NOT NULL,
    revoked_at datetime DEFAULT NULL,
    PRIMARY KEY (order_id),
    KEY plus_periods_user_window_idx (user_id, revoked_at, ends_at, starts_at),
    CONSTRAINT plus_periods_order_fk FOREIGN KEY (user_id, order_id) REFERENCES plus_orders (user_id, id) ON DELETE CASCADE,
    CONSTRAINT plus_periods_dates_chk CHECK (ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO plus_plans (code, name, duration_months)
VALUES ('plus-3m', 'MDAWiki Plus por 3 meses', 3), ('plus-12m', 'MDAWiki Plus por 12 meses', 12)
ON DUPLICATE KEY UPDATE code = plus_plans.code;
