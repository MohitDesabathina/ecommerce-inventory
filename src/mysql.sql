-- Run once in an empty stockroom schema with binary, case-sensitive keys.
CREATE TABLE product(sku VARCHAR(32) PRIMARY KEY,barcode VARCHAR(64) NOT NULL UNIQUE,title VARCHAR(180) NOT NULL) ENGINE=InnoDB;
CREATE TABLE stock(
 sku VARCHAR(32),warehouse VARCHAR(32),on_hand BIGINT NOT NULL,reserved BIGINT NOT NULL DEFAULT 0,
 reorder_at INT NOT NULL CHECK(reorder_at>=0),PRIMARY KEY(sku,warehouse),
 FOREIGN KEY(sku) REFERENCES product(sku),CHECK(reserved BETWEEN 0 AND on_hand)
) ENGINE=InnoDB;
CREATE TABLE request_lock(request VARCHAR(80) PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE event(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,request VARCHAR(80) NOT NULL UNIQUE,sku VARCHAR(32) NOT NULL,
 warehouse VARCHAR(32) NOT NULL,kind ENUM('opening','reserve') NOT NULL,
 physical_delta BIGINT NOT NULL,reserved_delta BIGINT NOT NULL,available BIGINT NOT NULL CHECK(available>=0),
 occurred_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(sku,warehouse) REFERENCES stock(sku,warehouse)
) ENGINE=InnoDB;
CREATE TABLE command(
 request VARCHAR(80) PRIMARY KEY,kind ENUM('ship','release','transfer','order','receive') NOT NULL,
 payload TEXT NOT NULL,receipt TEXT NOT NULL,occurred_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(request) REFERENCES request_lock(request)
) ENGINE=InnoDB;
CREATE TABLE movement(
 id BIGINT AUTO_INCREMENT PRIMARY KEY,request VARCHAR(80) NOT NULL,kind ENUM('ship','release','transfer','receive') NOT NULL,
 sku VARCHAR(32) NOT NULL,warehouse VARCHAR(32) NOT NULL,reservation VARCHAR(80),
 physical_delta BIGINT NOT NULL,reserved_delta BIGINT NOT NULL,available BIGINT NOT NULL CHECK(available>=0),
 occurred_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,UNIQUE(request,sku,warehouse),
 FOREIGN KEY(request) REFERENCES request_lock(request), FOREIGN KEY(reservation) REFERENCES event(request),
 FOREIGN KEY(sku,warehouse) REFERENCES stock(sku,warehouse),
 CHECK((kind='ship' AND reservation IS NOT NULL AND physical_delta=reserved_delta AND reserved_delta<0)
    OR (kind='release' AND reservation IS NOT NULL AND physical_delta=0 AND reserved_delta<0)
    OR (kind='transfer' AND reservation IS NULL AND physical_delta<>0 AND reserved_delta=0)
    OR (kind='receive' AND reservation IS NULL AND physical_delta>0 AND reserved_delta=0))
) ENGINE=InnoDB;
CREATE TABLE purchase_line(
 order_id VARCHAR(80),warehouse VARCHAR(32) NOT NULL,sku VARCHAR(32),
 ordered INT NOT NULL CHECK(ordered BETWEEN 1 AND 1000000),received INT NOT NULL DEFAULT 0, CHECK(received BETWEEN 0 AND ordered),
 PRIMARY KEY(order_id,sku), FOREIGN KEY(order_id) REFERENCES request_lock(request),
 FOREIGN KEY(sku,warehouse) REFERENCES stock(sku,warehouse)
) ENGINE=InnoDB;
CREATE VIEW ledger AS SELECT request,kind,sku,warehouse,physical_delta,reserved_delta,available FROM event
 UNION ALL SELECT request,kind,sku,warehouse,physical_delta,reserved_delta,available FROM movement;
CREATE VIEW reservation_balance AS
 SELECT e.request,e.sku,e.warehouse,e.reserved_delta AS quantity,
 CAST(e.reserved_delta+COALESCE(SUM(m.reserved_delta),0) AS SIGNED) AS remaining
 FROM event e LEFT JOIN movement m ON m.reservation=e.request WHERE e.kind='reserve' GROUP BY e.id;
CREATE TRIGGER event_fixed BEFORE UPDATE ON event FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable';
CREATE TRIGGER event_retained BEFORE DELETE ON event FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable';
CREATE TRIGGER movement_fixed BEFORE UPDATE ON movement FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable';
CREATE TRIGGER movement_retained BEFORE DELETE ON movement FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable';
CREATE TRIGGER command_fixed BEFORE UPDATE ON command FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable';
CREATE TRIGGER command_retained BEFORE DELETE ON command FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable';
INSERT INTO product VALUES ('FL-01','00003102','Field lantern'),('CB-04','00003103','Braided cable'),
 ('PK-09','00003104','Canvas pack'),('BT-03','00003105','Steel bottle');
INSERT INTO stock(sku,warehouse,on_hand,reorder_at) VALUES
 ('FL-01','EAST',7,3),('FL-01','WEST',14,4),('CB-04','EAST',19,5),('CB-04','WEST',2,4),
 ('PK-09','EAST',3,3),('PK-09','WEST',8,3),('BT-03','EAST',23,6),('BT-03','WEST',11,4);
INSERT INTO event(request,sku,warehouse,kind,physical_delta,reserved_delta,available)
 SELECT CONCAT('seed:',sku,':',warehouse),sku,warehouse,'opening',on_hand,0,on_hand FROM stock;
CREATE TABLE inventory_version(version INT PRIMARY KEY) ENGINE=InnoDB;
INSERT INTO inventory_version VALUES(3);
