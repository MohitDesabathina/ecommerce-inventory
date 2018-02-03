-- Existing events keep their original IDs, timestamps, uniqueness and triggers.
CREATE TABLE command(
    request TEXT PRIMARY KEY, kind TEXT NOT NULL CHECK(kind IN ('ship','release','transfer','order','receive')),
    payload TEXT NOT NULL, receipt TEXT NOT NULL, occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
) STRICT;
CREATE TABLE movement(
    id INTEGER PRIMARY KEY,
    request TEXT NOT NULL REFERENCES command(request) DEFERRABLE INITIALLY DEFERRED,
    kind TEXT NOT NULL, sku TEXT NOT NULL, warehouse TEXT NOT NULL,
    reservation TEXT REFERENCES event(request), physical_delta INTEGER NOT NULL,
    reserved_delta INTEGER NOT NULL, available INTEGER NOT NULL CHECK(available>=0),
    UNIQUE(request,sku,warehouse),
    FOREIGN KEY(sku,warehouse) REFERENCES stock,
    CHECK (
      (kind='ship' AND reservation IS NOT NULL AND physical_delta=reserved_delta AND reserved_delta<0)
      OR (kind='release' AND reservation IS NOT NULL AND physical_delta=0 AND reserved_delta<0)
      OR (kind='transfer' AND reservation IS NULL AND physical_delta<>0 AND reserved_delta=0)
      OR (kind='receive' AND reservation IS NULL AND physical_delta>0 AND reserved_delta=0)
    )
) STRICT;
CREATE INDEX movement_reservation ON movement(reservation);
CREATE INDEX event_position ON event(sku,warehouse);
CREATE INDEX movement_position ON movement(sku,warehouse);
CREATE TRIGGER separate_event BEFORE INSERT ON event
    WHEN EXISTS(SELECT 1 FROM command WHERE request=NEW.request)
    BEGIN SELECT RAISE(ABORT,'request conflict'); END;
CREATE TRIGGER separate_command BEFORE INSERT ON command
    WHEN EXISTS(SELECT 1 FROM event WHERE request=NEW.request)
    BEGIN SELECT RAISE(ABORT,'request conflict'); END;
CREATE TRIGGER command_immutable BEFORE UPDATE ON command BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER command_retained BEFORE DELETE ON command BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER movement_immutable BEFORE UPDATE ON movement BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER movement_retained BEFORE DELETE ON movement BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE VIEW reservation_balance AS
    SELECT e.request,e.sku,e.warehouse,e.reserved_delta AS quantity,
           e.reserved_delta+COALESCE(SUM(m.reserved_delta),0) AS remaining
    FROM event e LEFT JOIN movement m ON m.reservation=e.request
    WHERE e.kind='reserve' GROUP BY e.id;
CREATE VIEW ledger AS
    SELECT request,kind,sku,warehouse,physical_delta,reserved_delta,available FROM event
    UNION ALL
    SELECT request,kind,sku,warehouse,physical_delta,reserved_delta,available FROM movement;
PRAGMA user_version=2;
