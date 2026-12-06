CREATE DATABASE IF NOT EXISTS medimap CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE medimap;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  phone VARCHAR(20) DEFAULT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('user','pharmacy','admin') NOT NULL DEFAULT 'user',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS pharmacies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_id INT UNSIGNED DEFAULT NULL,
  name VARCHAR(150) NOT NULL,
  address VARCHAR(255) NOT NULL,
  city VARCHAR(100) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  email VARCHAR(150) DEFAULT NULL,
  latitude DECIMAL(10,7) DEFAULT NULL,
  longitude DECIMAL(10,7) DEFAULT NULL,
  opening_hours VARCHAR(100) DEFAULT 'Contact pharmacy',
  description TEXT DEFAULT NULL,
  is_approved TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pharmacy_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS pharmacy_admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pharmacy_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  access_role ENUM('owner','staff') NOT NULL DEFAULT 'owner',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pharmacy_admin (pharmacy_id,user_id),
  INDEX idx_pharmacy_admin_user (user_id,pharmacy_id),
  CONSTRAINT fk_pharmacy_admin_pharmacy FOREIGN KEY (pharmacy_id) REFERENCES pharmacies(id) ON DELETE CASCADE,
  CONSTRAINT fk_pharmacy_admin_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS medicines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pharmacy_id INT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  category VARCHAR(100) DEFAULT NULL,
  description VARCHAR(255) DEFAULT NULL,
  price DECIMAL(10,2) DEFAULT NULL,
  minimum_stock_level INT UNSIGNED NOT NULL DEFAULT 5,
  in_stock TINYINT(1) NOT NULL DEFAULT 1,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_medicine_pharmacy FOREIGN KEY (pharmacy_id) REFERENCES pharmacies(id) ON DELETE CASCADE,
  INDEX idx_medicine_name (name),
  INDEX idx_medicine_category (pharmacy_id,category)
);

DELIMITER //
DROP PROCEDURE IF EXISTS medimap_upgrade_inventory_columns//
CREATE PROCEDURE medimap_upgrade_inventory_columns()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='medicines' AND COLUMN_NAME='category'
  ) THEN
    ALTER TABLE medicines ADD COLUMN category VARCHAR(100) DEFAULT NULL AFTER name;
  END IF;
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='medicines' AND COLUMN_NAME='minimum_stock_level'
  ) THEN
    ALTER TABLE medicines ADD COLUMN minimum_stock_level INT UNSIGNED NOT NULL DEFAULT 5 AFTER price;
  END IF;
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='medicines' AND INDEX_NAME='idx_medicine_category'
  ) THEN
    ALTER TABLE medicines ADD INDEX idx_medicine_category (pharmacy_id,category);
  END IF;
END//
CALL medimap_upgrade_inventory_columns()//
DROP PROCEDURE medimap_upgrade_inventory_columns//
DELIMITER ;

CREATE TABLE IF NOT EXISTS medicine_stock (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  medicine_id INT UNSIGNED NOT NULL,
  pharmacy_id INT UNSIGNED NOT NULL,
  batch_number VARCHAR(100) NOT NULL,
  expiry_date DATE DEFAULT NULL,
  quantity INT NOT NULL DEFAULT 0,
  unit_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  last_update TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  verified_at TIMESTAMP NULL DEFAULT NULL,
  status ENUM('In Stock','Low Stock','Out of Stock','Expired') NOT NULL DEFAULT 'In Stock',
  created_by INT UNSIGNED NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_stock_batch (medicine_id, pharmacy_id, batch_number),
  INDEX idx_stock_pharmacy_medicine (pharmacy_id, medicine_id),
  CONSTRAINT fk_stock_medicine FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE CASCADE,
  CONSTRAINT fk_stock_pharmacy FOREIGN KEY (pharmacy_id) REFERENCES pharmacies(id) ON DELETE CASCADE,
  CONSTRAINT fk_stock_owner FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
  CHECK (quantity >= 0),
  CHECK (unit_price >= 0)
);

CREATE TABLE IF NOT EXISTS medicine_stock_history (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stock_id INT UNSIGNED NOT NULL,
  medicine_id INT UNSIGNED NOT NULL,
  pharmacy_id INT UNSIGNED NOT NULL,
  changed_by INT UNSIGNED NOT NULL,
  previous_quantity INT NOT NULL,
  new_quantity INT NOT NULL,
  delta_quantity INT NOT NULL,
  previous_price DECIMAL(10,2) DEFAULT NULL,
  new_price DECIMAL(10,2) DEFAULT NULL,
  notes VARCHAR(255) DEFAULT NULL,
  changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_history_stock FOREIGN KEY (stock_id) REFERENCES medicine_stock(id) ON DELETE CASCADE,
  CONSTRAINT fk_history_medicine FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE CASCADE,
  CONSTRAINT fk_history_pharmacy FOREIGN KEY (pharmacy_id) REFERENCES pharmacies(id) ON DELETE CASCADE,
  CONSTRAINT fk_history_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS stock_movements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pharmacy_id INT UNSIGNED NOT NULL,
  medicine_id INT UNSIGNED DEFAULT NULL,
  stock_id INT UNSIGNED DEFAULT NULL,
  changed_by INT UNSIGNED NOT NULL,
  movement_type ENUM('opening','adjustment','dispensed','deleted') NOT NULL,
  quantity_before BIGINT UNSIGNED NOT NULL DEFAULT 0,
  quantity_after BIGINT UNSIGNED NOT NULL DEFAULT 0,
  quantity_delta BIGINT NOT NULL DEFAULT 0,
  notes VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_movement_pharmacy FOREIGN KEY (pharmacy_id) REFERENCES pharmacies(id) ON DELETE CASCADE,
  CONSTRAINT fk_movement_medicine FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE SET NULL,
  CONSTRAINT fk_movement_stock FOREIGN KEY (stock_id) REFERENCES medicine_stock(id) ON DELETE SET NULL,
  CONSTRAINT fk_movement_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE RESTRICT,
  INDEX idx_movement_pharmacy_date (pharmacy_id,created_at),
  INDEX idx_movement_medicine_date (medicine_id,created_at)
);

CREATE TABLE IF NOT EXISTS pharmacy_messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NOT NULL,
  pharmacy_id INT UNSIGNED NOT NULL,
  medicine_id INT UNSIGNED DEFAULT NULL,
  medicine_name VARCHAR(150) NOT NULL,
  requested_quantity INT UNSIGNED NOT NULL,
  customer_message VARCHAR(1000) NOT NULL,
  availability_status ENUM('In Stock','Out of Stock','Insufficient') NOT NULL,
  available_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('awaiting_pharmacy','replied','dispensed') NOT NULL DEFAULT 'awaiting_pharmacy',
  pharmacy_reply VARCHAR(1000) DEFAULT NULL,
  reply_price DECIMAL(10,2) DEFAULT NULL,
  collection_instructions VARCHAR(1000) DEFAULT NULL,
  replied_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_message_customer FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_message_pharmacy FOREIGN KEY (pharmacy_id) REFERENCES pharmacies(id) ON DELETE CASCADE,
  CONSTRAINT fk_message_medicine FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE SET NULL,
  INDEX idx_messages_pharmacy_status (pharmacy_id, status, id),
  INDEX idx_messages_customer (customer_id, id),
  CHECK (requested_quantity > 0),
  CHECK (reply_price IS NULL OR reply_price >= 0)
);

CREATE TABLE IF NOT EXISTS pharmacy_replies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id INT UNSIGNED NOT NULL,
  pharmacy_id INT UNSIGNED NOT NULL,
  replied_by INT UNSIGNED NOT NULL,
  reply_text VARCHAR(1000) NOT NULL,
  quoted_price DECIMAL(10,2) DEFAULT NULL,
  collection_instructions VARCHAR(1000) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_reply_message FOREIGN KEY (message_id) REFERENCES pharmacy_messages(id) ON DELETE CASCADE,
  CONSTRAINT fk_reply_pharmacy FOREIGN KEY (pharmacy_id) REFERENCES pharmacies(id) ON DELETE CASCADE,
  CONSTRAINT fk_reply_user FOREIGN KEY (replied_by) REFERENCES users(id) ON DELETE RESTRICT,
  CHECK (quoted_price IS NULL OR quoted_price >= 0),
  INDEX idx_replies_message (message_id,created_at)
);

CREATE TABLE IF NOT EXISTS customer_notifications (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  message_id INT UNSIGNED NOT NULL,
  notification_text VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_notification_message FOREIGN KEY (message_id) REFERENCES pharmacy_messages(id) ON DELETE CASCADE,
  INDEX idx_notifications_unread (user_id, read_at, id)
);

INSERT IGNORE INTO pharmacy_admins (pharmacy_id,user_id,access_role)
SELECT id,owner_id,'owner' FROM pharmacies WHERE owner_id IS NOT NULL;

-- Demo admin. Change this password after first login.
-- Email: admin@medimap.local | Password: Admin@123
INSERT IGNORE INTO users (name,email,phone,password_hash,role)
VALUES ('Medimap Admin','admin@medimap.local','9999999999',
'$2y$10$6e5cE3r5Jj7vB3H5bH8v5O9y1Kq4xkP9B6f1Q8l3qz7b2e4N0cZ5K','admin');

-- Demo records; edit the locations and contact details to real verified data.
INSERT INTO pharmacies (name,address,city,phone,email,latitude,longitude,opening_hours,description,is_approved)
SELECT 'City Care Pharmacy','MG Road, near City Bus Stand','Tumakuru','079-42814304','citycare@example.com',13.3410,77.1010,'9:00 AM – 10:00 PM','Demo listing. Call to confirm medicine availability.',1
WHERE NOT EXISTS (SELECT 1 FROM pharmacies WHERE name='City Care Pharmacy' AND city='Tumakuru');

UPDATE pharmacies SET phone='079-42814304'
WHERE name='City Care Pharmacy' AND city='Tumakuru';

INSERT INTO pharmacies (name,address,city,phone,email,latitude,longitude,opening_hours,description,is_approved)
SELECT 'Health Plus Medicals','BH Road, opposite main market','Tumakuru','9876501234','healthplus@example.com',13.3375,77.1170,'8:00 AM – 11:00 PM','Demo listing. Call to confirm medicine availability.',1
WHERE NOT EXISTS (SELECT 1 FROM pharmacies WHERE name='Health Plus Medicals' AND city='Tumakuru');

INSERT INTO medicines (pharmacy_id,name,description,price,in_stock)
SELECT p.id,'Paracetamol','Example listing; consult a qualified professional.',25.00,1 FROM pharmacies p
WHERE p.name='City Care Pharmacy' AND NOT EXISTS (SELECT 1 FROM medicines m WHERE m.pharmacy_id=p.id AND m.name='Paracetamol');

INSERT INTO medicines (pharmacy_id,name,description,price,in_stock)
SELECT p.id,'ORS','Example listing; consult a qualified professional.',22.00,1 FROM pharmacies p
WHERE p.name='Health Plus Medicals' AND NOT EXISTS (SELECT 1 FROM medicines m WHERE m.pharmacy_id=p.id AND m.name='ORS');

INSERT IGNORE INTO pharmacy_admins (pharmacy_id,user_id,access_role)
SELECT id,owner_id,'owner' FROM pharmacies WHERE owner_id IS NOT NULL;

INSERT INTO medicine_stock (medicine_id,pharmacy_id,batch_number,expiry_date,quantity,unit_price,status,created_by)
SELECT m.id,p.id,'DEMO-PARA-01','2027-12-31',20,25.00,'In Stock',u.id
FROM pharmacies p
JOIN medicines m ON m.pharmacy_id=p.id AND LOWER(m.name)='paracetamol'
JOIN users u ON u.role='admin'
WHERE p.name='City Care Pharmacy'
AND NOT EXISTS (SELECT 1 FROM medicine_stock s WHERE s.medicine_id=m.id AND s.pharmacy_id=p.id AND s.batch_number='DEMO-PARA-01')
LIMIT 1;

INSERT INTO medicine_stock (medicine_id,pharmacy_id,batch_number,expiry_date,quantity,unit_price,status,created_by)
SELECT m.id,p.id,'DEMO-ORS-01','2027-12-31',15,22.00,'In Stock',u.id
FROM pharmacies p
JOIN medicines m ON m.pharmacy_id=p.id AND LOWER(m.name)='ors'
JOIN users u ON u.role='admin'
WHERE p.name='Health Plus Medicals'
AND NOT EXISTS (SELECT 1 FROM medicine_stock s WHERE s.medicine_id=m.id AND s.pharmacy_id=p.id AND s.batch_number='DEMO-ORS-01')
LIMIT 1;

INSERT INTO stock_movements (pharmacy_id,medicine_id,stock_id,changed_by,movement_type,quantity_before,quantity_after,quantity_delta,notes)
SELECT s.pharmacy_id,s.medicine_id,s.id,s.created_by,'opening',0,s.quantity,s.quantity,'Sample batch seeded'
FROM medicine_stock s
WHERE s.batch_number IN ('DEMO-PARA-01','DEMO-ORS-01')
AND NOT EXISTS (SELECT 1 FROM stock_movements sm WHERE sm.stock_id=s.id AND sm.movement_type='opening');
