-- Only the private, disposable SQLite demo and the feature tests use this file.
CREATE TABLE v2_user (
    id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password TEXT NOT NULL, password_algo TEXT, password_salt TEXT, uuid TEXT, token TEXT UNIQUE,
    invite_user_id INTEGER, telegram_id INTEGER, group_id INTEGER, plan_id INTEGER,
    device_limit INTEGER, last_login_at INTEGER, is_admin INTEGER DEFAULT 0,
    is_staff INTEGER DEFAULT 0, banned INTEGER DEFAULT 0, u INTEGER DEFAULT 0,
    d INTEGER DEFAULT 0, transfer_enable INTEGER DEFAULT 0, speed_limit INTEGER,
    expired_at INTEGER DEFAULT 0, created_at INTEGER, updated_at INTEGER, auto_renewal INTEGER DEFAULT 0,
    remind_expire INTEGER DEFAULT 1, remind_traffic INTEGER DEFAULT 1, balance INTEGER DEFAULT 0,
    commission_balance INTEGER DEFAULT 0, commission_type INTEGER DEFAULT 0,
    discount INTEGER, commission_rate INTEGER, t INTEGER DEFAULT 0
);
CREATE TABLE v2_user_device (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES v2_user(id) ON DELETE CASCADE,
    slot INTEGER, name TEXT, hwid_hash TEXT, uuid TEXT UNIQUE, created_at INTEGER, updated_at INTEGER,
    UNIQUE(user_id, hwid_hash), UNIQUE(user_id, slot)
);
INSERT INTO sqlite_sequence (name,seq) VALUES ('v2_user_device',999999999);
CREATE TABLE v2_plan (
    id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER DEFAULT 1, transfer_enable INTEGER,
    device_limit INTEGER, name TEXT, speed_limit INTEGER, show INTEGER DEFAULT 1,
    sort INTEGER, renew INTEGER DEFAULT 1, content TEXT, month_price INTEGER,
    quarter_price INTEGER, half_year_price INTEGER, year_price INTEGER, two_year_price INTEGER,
    three_year_price INTEGER, onetime_price INTEGER, reset_price INTEGER,
    reset_traffic_method INTEGER, capacity_limit INTEGER, created_at INTEGER, updated_at INTEGER
);
CREATE TABLE v2_order (
    id INTEGER PRIMARY KEY AUTOINCREMENT, invite_user_id INTEGER, user_id INTEGER, plan_id INTEGER,
    coupon_id INTEGER, payment_id INTEGER, type INTEGER, period TEXT, trade_no TEXT UNIQUE,
    callback_no TEXT, total_amount INTEGER, handling_amount INTEGER, discount_amount INTEGER,
    surplus_amount INTEGER, refund_amount INTEGER, balance_amount INTEGER, surplus_order_ids TEXT,
    status INTEGER DEFAULT 0, commission_status INTEGER, commission_balance INTEGER,
    actual_commission_balance INTEGER, paid_at INTEGER, created_at INTEGER, updated_at INTEGER
);
CREATE TABLE v2_payment (
    id INTEGER PRIMARY KEY, name TEXT, payment TEXT, icon TEXT, handling_fee_fixed INTEGER,
    handling_fee_percent INTEGER, enable INTEGER, sort INTEGER
);
CREATE TABLE v2_coupon (id INTEGER PRIMARY KEY, code TEXT);
CREATE TABLE v2_invite_code (id INTEGER PRIMARY KEY, code TEXT, status INTEGER DEFAULT 0, user_id INTEGER,
    pv INTEGER DEFAULT 0, created_at INTEGER, updated_at INTEGER);
CREATE TABLE v2_notice (id INTEGER PRIMARY KEY, show INTEGER, title TEXT, content TEXT, tags TEXT, created_at INTEGER);
CREATE TABLE v2_ticket (id INTEGER PRIMARY KEY, user_id INTEGER, status INTEGER, created_at INTEGER);
CREATE TABLE v2_ticket_message (id INTEGER PRIMARY KEY, user_id INTEGER, ticket_id INTEGER, message TEXT,
    created_at INTEGER, updated_at INTEGER);
CREATE TABLE v2_mail_log (id INTEGER PRIMARY KEY, email TEXT, subject TEXT, template_name TEXT, error TEXT,
    created_at INTEGER, updated_at INTEGER);
CREATE TABLE v2_knowledge (id INTEGER PRIMARY KEY, category TEXT, title TEXT, body TEXT, language TEXT,
    show INTEGER, sort INTEGER, updated_at INTEGER);
CREATE TABLE v2_commission_log (id INTEGER PRIMARY KEY, invite_user_id INTEGER, user_id INTEGER, get_amount INTEGER,
    trade_no TEXT, order_amount INTEGER, created_at INTEGER, updated_at INTEGER);
CREATE TABLE v2_stat_user (id INTEGER PRIMARY KEY, user_id INTEGER, u INTEGER, d INTEGER,
    record_at INTEGER, server_rate TEXT);
CREATE TABLE v2_server_vless (
    id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, host TEXT, port INTEGER, server_port INTEGER,
    parent_id INTEGER, sort INTEGER, created_at INTEGER, updated_at INTEGER, rate TEXT,
    group_id TEXT, show INTEGER, network TEXT, network_settings TEXT, tls INTEGER,
    tls_settings TEXT, flow TEXT, encryption TEXT, encryption_settings TEXT
);
CREATE TABLE v2_server_vmess (id INTEGER PRIMARY KEY, sort INTEGER);
CREATE TABLE v2_server_trojan (id INTEGER PRIMARY KEY, sort INTEGER);
CREATE TABLE v2_server_shadowsocks (id INTEGER PRIMARY KEY, sort INTEGER);
CREATE TABLE v2_server_anytls (id INTEGER PRIMARY KEY, sort INTEGER);
CREATE TABLE v2_server_tuic (id INTEGER PRIMARY KEY, sort INTEGER);
CREATE TABLE v2_server_v2node (id INTEGER PRIMARY KEY, sort INTEGER);
CREATE TABLE v2_server_hysteria (id INTEGER PRIMARY KEY, sort INTEGER);
