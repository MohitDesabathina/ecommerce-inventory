CREATE TABLE purchase_line(
    order_id TEXT NOT NULL REFERENCES command(request) DEFERRABLE INITIALLY DEFERRED,
    warehouse TEXT NOT NULL, sku TEXT NOT NULL,
    ordered INTEGER NOT NULL CHECK(ordered BETWEEN 1 AND 1000000),
    received INTEGER NOT NULL DEFAULT 0 CHECK(received BETWEEN 0 AND ordered),
    PRIMARY KEY(order_id,sku),
    FOREIGN KEY(sku,warehouse) REFERENCES stock
) STRICT;
CREATE INDEX open_lines ON purchase_line(order_id,sku) WHERE received<ordered;
PRAGMA user_version=3;
