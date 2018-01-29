CREATE TABLE product(
    sku TEXT PRIMARY KEY, barcode TEXT NOT NULL UNIQUE, title TEXT NOT NULL
) STRICT;
CREATE TABLE stock(
    sku TEXT REFERENCES product, warehouse TEXT, on_hand INTEGER NOT NULL,
    reserved INTEGER NOT NULL DEFAULT 0, reorder_at INTEGER NOT NULL CHECK(reorder_at>=0),
    PRIMARY KEY(sku,warehouse), CHECK(reserved BETWEEN 0 AND on_hand)
) STRICT;
CREATE TABLE event(
    id INTEGER PRIMARY KEY, request TEXT NOT NULL UNIQUE, sku TEXT NOT NULL, warehouse TEXT NOT NULL,
    kind TEXT NOT NULL CHECK(kind IN ('opening','reserve')),
    physical_delta INTEGER NOT NULL, reserved_delta INTEGER NOT NULL,
    available INTEGER NOT NULL CHECK(available>=0),
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(sku,warehouse) REFERENCES stock
) STRICT;
CREATE TRIGGER immutable_update BEFORE UPDATE ON event BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER immutable_delete BEFORE DELETE ON event BEGIN SELECT RAISE(ABORT,'immutable'); END;

INSERT INTO product VALUES ('FL-01','00003102','Field lantern'),('CB-04','00003103','Braided cable'),
 ('PK-09','00003104','Canvas pack'),('BT-03','00003105','Steel bottle');
INSERT INTO stock(sku,warehouse,on_hand,reorder_at) VALUES
 ('FL-01','EAST',7,3),('FL-01','WEST',14,4),('CB-04','EAST',19,5),('CB-04','WEST',2,4),
 ('PK-09','EAST',3,3),('PK-09','WEST',8,3),('BT-03','EAST',23,6),('BT-03','WEST',11,4);
INSERT INTO event(request,sku,warehouse,kind,physical_delta,reserved_delta,available)
 SELECT 'seed:'||sku||':'||warehouse,sku,warehouse,'opening',on_hand,0,on_hand FROM stock;
PRAGMA application_id=1398034243;
PRAGMA user_version=1;
