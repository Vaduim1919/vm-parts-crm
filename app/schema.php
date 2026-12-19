<?php
// Таблиці. Кожна версія виконується один раз; нові зміни додаються наступним номером.
return [1 => [
"CREATE TABLE settings (k VARCHAR(60) PRIMARY KEY, v MEDIUMTEXT NOT NULL)",
"CREATE TABLE users (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, login VARCHAR(80) NOT NULL UNIQUE, pass VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'manager', perms TEXT, active TINYINT NOT NULL DEFAULT 1, seen_at DATETIME NULL)",
"CREATE TABLE login_fails (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(45) NOT NULL, at DATETIME NOT NULL, KEY (ip))",
"CREATE TABLE statuses (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, code VARCHAR(20) NULL UNIQUE, name VARCHAR(60) NOT NULL, color VARCHAR(9) NOT NULL DEFAULT '#64748b', stage VARCHAR(10) NOT NULL DEFAULT 'work', stock_out TINYINT NOT NULL DEFAULT 0, on_board TINYINT NOT NULL DEFAULT 1, sort INT NOT NULL DEFAULT 0)",
"CREATE TABLE contacts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NOT NULL, is_client TINYINT NOT NULL DEFAULT 1, is_supplier TINYINT NOT NULL DEFAULT 0, phone VARCHAR(40) NOT NULL DEFAULT '', phone_n VARCHAR(20) NOT NULL DEFAULT '', phone2 VARCHAR(40) NOT NULL DEFAULT '', email VARCHAR(120) NOT NULL DEFAULT '', city VARCHAR(120) NOT NULL DEFAULT '', address VARCHAR(255) NOT NULL DEFAULT '', car VARCHAR(190) NOT NULL DEFAULT '', source VARCHAR(40) NOT NULL DEFAULT '', note TEXT, created_at DATETIME NOT NULL, KEY (phone_n), KEY (name), KEY (is_supplier))",
"CREATE TABLE products (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sku VARCHAR(80) NOT NULL DEFAULT '', sku_n VARCHAR(80) NOT NULL DEFAULT '', name VARCHAR(255) NOT NULL, brand VARCHAR(80) NOT NULL DEFAULT '', category VARCHAR(120) NOT NULL DEFAULT '', barcode VARCHAR(60) NOT NULL DEFAULT '', place VARCHAR(60) NOT NULL DEFAULT '', cost DECIMAL(12,2) NOT NULL DEFAULT 0, price DECIMAL(12,2) NOT NULL DEFAULT 0, qty DECIMAL(12,2) NOT NULL DEFAULT 0, min_qty DECIMAL(12,2) NOT NULL DEFAULT 0, supplier_id INT UNSIGNED NULL, note TEXT, active TINYINT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, KEY (sku_n), KEY (barcode), KEY (name(100)), KEY (active))",
"CREATE TABLE orders (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, num INT UNSIGNED NOT NULL UNIQUE, status_id INT UNSIGNED NOT NULL, status_at DATETIME NOT NULL, client_id INT UNSIGNED NULL, manager_id INT UNSIGNED NULL, source VARCHAR(40) NOT NULL DEFAULT '', ext_cab VARCHAR(20) NULL, ext_id VARCHAR(40) NULL, car VARCHAR(190) NOT NULL DEFAULT '', note TEXT, client_note TEXT, alert VARCHAR(190) NOT NULL DEFAULT '', ship VARCHAR(10) NOT NULL DEFAULT 'np', ship_city VARCHAR(190) NOT NULL DEFAULT '', ship_city_ref VARCHAR(40) NOT NULL DEFAULT '', ship_wh VARCHAR(255) NOT NULL DEFAULT '', ship_wh_ref VARCHAR(40) NOT NULL DEFAULT '', ttn VARCHAR(40) NOT NULL DEFAULT '', ttn_ref VARCHAR(40) NOT NULL DEFAULT '', track_code INT NULL, track_text VARCHAR(255) NOT NULL DEFAULT '', track_at DATETIME NULL, arrived_at DATETIME NULL, pay VARCHAR(10) NOT NULL DEFAULT 'cod', discount DECIMAL(12,2) NOT NULL DEFAULT 0, total DECIMAL(12,2) NOT NULL DEFAULT 0, cost DECIMAL(12,2) NOT NULL DEFAULT 0, fee DECIMAL(12,2) NOT NULL DEFAULT 0, profit DECIMAL(12,2) NOT NULL DEFAULT 0, paid DECIMAL(12,2) NOT NULL DEFAULT 0, paid0 DECIMAL(12,2) NOT NULL DEFAULT 0, legacy TINYINT NOT NULL DEFAULT 0, ver INT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, closed_at DATETIME NULL, UNIQUE KEY ext (ext_cab, ext_id), KEY (status_id, status_at), KEY (client_id), KEY (created_at), KEY (closed_at), KEY (ttn))",
"CREATE TABLE order_items (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NULL, sku VARCHAR(80) NOT NULL DEFAULT '', name VARCHAR(255) NOT NULL, qty DECIMAL(12,2) NOT NULL DEFAULT 1, price DECIMAL(12,2) NOT NULL DEFAULT 0, cost DECIMAL(12,2) NOT NULL DEFAULT 0, supplier_id INT UNSIGNED NULL, buy VARCHAR(10) NOT NULL DEFAULT 'stock', sort INT NOT NULL DEFAULT 0, KEY (order_id), KEY (product_id), KEY (buy))",
"CREATE TABLE stock_moves (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_id INT UNSIGNED NOT NULL, qty DECIMAL(12,2) NOT NULL, cost DECIMAL(12,2) NOT NULL DEFAULT 0, kind VARCHAR(12) NOT NULL, order_id INT UNSIGNED NULL, receipt_id INT UNSIGNED NULL, note VARCHAR(255) NOT NULL DEFAULT '', user_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, KEY (product_id), KEY (order_id), KEY (receipt_id), KEY (created_at))",
"CREATE TABLE receipts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, num INT UNSIGNED NOT NULL UNIQUE, supplier_id INT UNSIGNED NULL, invoice VARCHAR(60) NOT NULL DEFAULT '', total DECIMAL(12,2) NOT NULL DEFAULT 0, note VARCHAR(255) NOT NULL DEFAULT '', user_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, KEY (supplier_id), KEY (created_at))",
"CREATE TABLE receipt_items (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, receipt_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, order_item_id INT UNSIGNED NULL, qty DECIMAL(12,2) NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, KEY (receipt_id), KEY (product_id), KEY (order_item_id))",
"CREATE TABLE accounts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'cash', sort INT NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1)",
"CREATE TABLE money (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id INT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL, kind VARCHAR(12) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '', order_id INT UNSIGNED NULL, receipt_id INT UNSIGNED NULL, contact_id INT UNSIGNED NULL, pair_id INT UNSIGNED NULL, note VARCHAR(255) NOT NULL DEFAULT '', user_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, KEY (account_id, created_at), KEY (order_id), KEY (contact_id), KEY (receipt_id), KEY (created_at))",
"CREATE TABLE events (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, kind VARCHAR(10) NOT NULL DEFAULT 'log', text TEXT NOT NULL, created_at DATETIME NOT NULL, KEY (order_id))",
"CREATE TABLE files (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, path VARCHAR(80) NOT NULL, mime VARCHAR(80) NOT NULL, size INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, KEY (order_id))",
"CREATE TABLE leads (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NOT NULL DEFAULT '', phone VARCHAR(40) NOT NULL DEFAULT '', car VARCHAR(190) NOT NULL DEFAULT '', text TEXT, source VARCHAR(40) NOT NULL DEFAULT '', status VARCHAR(10) NOT NULL DEFAULT 'new', reason VARCHAR(80) NOT NULL DEFAULT '', remind_at DATETIME NULL, reminded TINYINT NOT NULL DEFAULT 0, manager_id INT UNSIGNED NULL, order_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, KEY (status), KEY (remind_at))",
"INSERT INTO statuses (code,name,color,stage,stock_out,on_board,sort) VALUES
 ('new','Нові','#2563eb','new',0,1,10),('buy','Закупити','#c2410c','work',0,1,20),('wait','Чекаємо товар','#a16207','work',0,1,30),('pack','Зібрати й відправити','#7c3aed','work',0,1,40),
 ('sent','В дорозі','#0e7490','ship',1,1,50),('arrived','На відділенні','#0369a1','ship',1,1,60),('taken','Забрали, чекаємо гроші','#4d7c0f','ship',1,1,70),('returning','Повертається','#b91c1c','ship',1,1,80),
 ('done','Виконано','#15803d','done',1,0,90),('refused','Відмова','#6b7280','cancel',0,0,100)",
"INSERT INTO accounts (name,kind,sort) VALUES ('Готівка','cash',1),('Рахунок ФОП','bank',2),('Картка','card',3)",
], 2 => [
"ALTER TABLE products ADD code VARCHAR(80) NOT NULL DEFAULT '' AFTER sku_n, ADD price2 DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER price, ADD KEY (code), ADD KEY (category), ADD KEY (supplier_id)",
"ALTER TABLE contacts ADD ext VARCHAR(40) NULL, ADD balance0 DECIMAL(12,2) NULL, ADD KEY (ext), ADD KEY (created_at)",
"ALTER TABLE receipts ADD legacy TINYINT NOT NULL DEFAULT 0",
"ALTER TABLE money ADD ext VARCHAR(40) NULL, ADD UNIQUE KEY (ext)",
"ALTER TABLE orders ADD KEY (source), ADD KEY (manager_id)",
"ALTER TABLE leads ADD ext VARCHAR(40) NULL, ADD KEY (ext)",
"CREATE TABLE ro_raw (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(12) NOT NULL, ext_id BIGINT NOT NULL, parent BIGINT NOT NULL DEFAULT 0, json MEDIUMTEXT NOT NULL, UNIQUE KEY k (kind, ext_id, parent))",
], 3 => [
"CREATE TABLE tasks (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, text VARCHAR(500) NOT NULL, due_at DATETIME NULL, done_at DATETIME NULL, reminded TINYINT NOT NULL DEFAULT 0, user_id INT UNSIGNED NULL, order_id INT UNSIGNED NULL, contact_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, KEY (order_id), KEY (contact_id), KEY (done_at, due_at))",
], 4 => [
"ALTER TABLE orders ADD pub VARCHAR(32) NULL, ADD UNIQUE KEY (pub)",
], 5 => [
"ALTER TABLE order_items ADD ret DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER qty",
"ALTER TABLE receipts ADD parent_id INT UNSIGNED NULL, ADD KEY (parent_id)",
"CREATE TABLE counts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, category VARCHAR(120) NOT NULL DEFAULT '', supplier_id INT UNSIGNED NULL, user_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, closed_at DATETIME NULL, changed INT NOT NULL DEFAULT 0, total DECIMAL(12,2) NOT NULL DEFAULT 0)",
"CREATE TABLE count_items (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, count_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, expected DECIMAL(12,2) NOT NULL, fact DECIMAL(12,2) NOT NULL, UNIQUE KEY u (count_id, product_id))",
"ALTER TABLE users ADD pay_pct DECIMAL(5,2) NOT NULL DEFAULT 0, ADD pay_fix DECIMAL(12,2) NOT NULL DEFAULT 0, ADD pay_base VARCHAR(8) NOT NULL DEFAULT 'profit'",
"ALTER TABLE money ADD staff_id INT UNSIGNED NULL, ADD pay_for CHAR(7) NULL, ADD KEY (staff_id, pay_for)",
], 6 => [
"CREATE TABLE returns (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL, item_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NULL, name VARCHAR(255) NOT NULL, qty DECIMAL(12,2) NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, cost DECIMAL(12,2) NOT NULL DEFAULT 0, bad TINYINT NOT NULL DEFAULT 0, reason VARCHAR(80) NOT NULL DEFAULT '', user_id INT UNSIGNED NULL, created_at DATETIME NOT NULL, KEY (order_id), KEY (created_at))",
"INSERT INTO returns (order_id,item_id,product_id,name,qty,price,cost,created_at) SELECT i.order_id,i.id,i.product_id,i.name,i.ret,i.price,i.cost,COALESCE(o.updated_at,o.created_at) FROM order_items i JOIN orders o ON o.id=i.order_id WHERE i.ret>0",
"ALTER TABLE contacts ADD flag VARCHAR(8) NOT NULL DEFAULT '', ADD discount DECIMAL(5,2) NOT NULL DEFAULT 0",
"CREATE TABLE contact_cars (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, contact_id INT UNSIGNED NOT NULL, car VARCHAR(190) NOT NULL, vin VARCHAR(40) NOT NULL DEFAULT '', plate VARCHAR(20) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, KEY (contact_id), KEY (vin))",
"CREATE TABLE contact_notes (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, contact_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, text TEXT NOT NULL, created_at DATETIME NOT NULL, KEY (contact_id))",
], 7 => [
"ALTER TABLE contacts ADD debt0 DECIMAL(12,2) NULL, ADD person VARCHAR(190) NOT NULL DEFAULT ''",
"ALTER TABLE receipts MODIFY num INT NOT NULL",
], 8 => [
"UPDATE money SET category=CASE category WHEN 'Client''s payment for service, goods' THEN 'Оплата від клієнта' WHEN 'Payout' THEN 'Виплата' WHEN 'Prepayment' THEN 'Передоплата' WHEN 'Payments to suppliers of goods and spare parts' THEN 'Оплата постачальнику' WHEN 'Clients refund' THEN 'Повернення клієнту' WHEN 'Refunds from the supplier' THEN 'Повернення від постачальника' WHEN 'RO App' THEN 'Без статті' ELSE category END WHERE ext IS NOT NULL",
], 9 => [
"ALTER TABLE orders ADD prom_ref VARCHAR(60) NULL, ADD KEY (prom_ref)",
], 10 => [
"ALTER TABLE users ADD totp VARCHAR(190) NOT NULL DEFAULT '', ADD totp_at BIGINT NOT NULL DEFAULT 0, ADD recovery TEXT NULL, ADD sess INT NOT NULL DEFAULT 1",
"ALTER TABLE login_fails ADD login VARCHAR(80) NOT NULL DEFAULT '', ADD KEY (login)",
"CREATE TABLE sec_log (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NULL, ip VARCHAR(45) NOT NULL DEFAULT '', ua VARCHAR(60) NOT NULL DEFAULT '', act VARCHAR(20) NOT NULL, text VARCHAR(255) NOT NULL DEFAULT '', at DATETIME NOT NULL, KEY (at), KEY (act, at), KEY (user_id))",
], 11 => [
"ALTER TABLE orders ADD np_reg VARCHAR(90) NOT NULL DEFAULT ''",
"ALTER TABLE products ADD pack VARCHAR(40) NOT NULL DEFAULT ''",
], 12 => [
"CREATE TABLE logins (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, h CHAR(64) NOT NULL, ip VARCHAR(45) NOT NULL DEFAULT '', ua VARCHAR(60) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, seen_at DATETIME NOT NULL, UNIQUE KEY (h), KEY (user_id))",
"CREATE TABLE once (id VARCHAR(60) PRIMARY KEY, res TEXT NOT NULL, at DATETIME NOT NULL, KEY (at))",
]];
