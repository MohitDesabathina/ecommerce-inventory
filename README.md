# Stockroom · E-commerce Inventory

Track what a warehouse can sell now and what it expects to receive. The PHP application separates reservations from physical stock and reconciles movement history against current balances.

[Implementation](src/Movements.php) · [Tests](tests/InventoryTest.php) · [Specification](SPEC.md) · [Screenshot](docs/filtered-light.png) · [CI runs](https://github.com/MohitDesabathina/ecommerce-inventory/actions/workflows/ci.yml)

[Regression test](https://github.com/MohitDesabathina/ecommerce-inventory/blob/d7b039e3b1998823ebee8d0527d3d7376af2736e/tests/InventoryTest.php#L47) · Follow repeated partial settlements and retries against the same inventory records.

> **Project history.** The [original specification](https://github.com/MohitDesabathina/ecommerce-inventory/blob/94a0e8dd44c7b6a6dadcff479bb265121a7a980b/SPEC.md#L3) assigns this demo to 2018 and records December 29, 2026 as the start of implementation. Commit dates include reconstructed milestones. Published on GitHub in December 2026. [Development notes](STATUS.md) explain the dates and the scope of the tests.

Stock shows outstanding inbound units by SKU and warehouse. Projected units equal on hand minus
reservations plus open purchase quantities less receipts. Only current available stock can be reserved.
Under Purchase orders, choose a location and **Fill shortages** to draft quantities for empty (zero)
lines. The gap is the smallest quantity that raises projected inventory above the inclusive low
threshold. The form caps each suggestion at one million units. Review delivery timing and demand
before submitting. This snapshot assumes every outstanding order arrives and no further demand.

The SQLite build supports lookup, reservations, shipments, transfers and purchase orders at two warehouses. It uses only synthetic data. Keep it on loopback.

![Windows browser showing the eight seeded stock positions](docs/filtered-light.png)

[Dark theme](docs/filtered-dark.png)

## Windows x64

Run `setup.bat` once. It downloads the [official PHP Windows build](https://windows.php.net/download/) pinned in runtime.windows-x64.lock, checks SHA-256 before extraction and probes PHP 8.4.29 with PDO SQLite. Use `setup.bat offline` with the same cached ZIP and checksum-pinned PHPUnit 13.5.7 PHAR in .tools/cache. No system PHP changes. Use `run.bat` and open http://127.0.0.1:8731/ in a modern browser. Stop the local server with Ctrl+C.

Search for 00003102 to see both lantern locations. Reserve units on the EAST row. Reload to check the available number. Open Reservations to release or ship part or all of the hold. Use Move on the stock table to transfer available units. Create and receive deliveries in Purchase orders. Do not use this build for real orders. The SQLite file is .runtime/stock.sqlite. The UI offers a same-ID retry on an uncertain response, stored for the current browser tab across reloads.

Run `verify.bat fast` for syntax and SQLite behavior or `verify.bat full` for additional independent processes and an HTTP restart. Fixtures remain under .runtime. The full command currently verifies the implemented SQLite slice only. The separate Windows InnoDB check uses PowerShell 7 and a portable MySQL 8.4.13 directory. Run `./tests/mysql.ps1 C:/path/to/mysql-8.4` in a fresh PowerShell process. It starts a private loopback server with a fresh schema, runs the shared allocation race and MySQL workflows, then stops its own server. Keep .runtime private. It contains test data, logs and generated test credentials. The script never targets existing MySQL data. Fast and full include PHPUnit from the official pinned PHAR. The private release check requires PowerShell 7, installed Chrome, and the portable MySQL binary for full engine coverage.

To run against an already provisioned local test instance, create an empty stockroom database with utf8mb4_0900_bin, apply src/mysql.sql once and grant the local stockroom user SELECT and INSERT plus UPDATE on stock, purchase_line and request_lock. Set STOCKROOM_ENGINE=mysql, STOCKROOM_PORT and STOCKROOM_PASSWORD in the server environment before run.bat. Leave these unset for SQLite.

## Mac

**macOS is not runtime-verified.** Run `sh setup.sh`, `sh run.sh` and `sh verify.sh full`. Apple Silicon setup downloads a pinned [StaticPHP common build](https://static-php.dev/en/guide/prebuilt-binaries.html) and PHPUnit to .tools/cache. Keep both for `sh setup.sh offline`. Intel requires installed PHP 8.4.29 with PDO SQLite, mbstring and the PHPUnit XML extensions. The shell suite covers SQLite. The portable InnoDB test harness currently targets Windows.

## Release verification

From a PowerShell 7 prompt run `./tests/release.ps1 -Online -MySQLHome ../../.tools/mysql-8.4` with the pinned portable server available at that location. This uses Node 24, Google Chrome and an available loopback port 8731. The script prints a fresh .runtime folder containing private evidence and a source ZIP. For cache-only checks omit -Online. The ZIP excludes runtimes and generated data. Do not share the entire evidence directory.

| Platform | Evidence |
|---|---|
| Windows x64 | Clean online and offline SQLite, browser, PHPUnit and portable MySQL tested |
| macOS arm64 | Archive hash and shell syntax checked. No runtime result |
| macOS Intel | Preinstalled PHP required. No runtime result |

## API

GET /api/v1/stock?q=FL-01 returns balances for the exact SKU or barcode. Add page=1 for 50-row pages with a more flag and low=1 for positions at or below their reorder point. The purchase form still loads the full catalogue. POST /api/v1/reservations accepts JSON with X-Inventory set to reserve. All writes require the same header. GET /api/v1/reservations and /api/v1/orders list outstanding work. POST /api/v1/release or /ship with request, reservation and quantity. Transfer uses sku, from, to and quantity. Under the same API prefix, order takes warehouse and lines, receive takes order and lines. Lines map SKU to integer units. Every write needs a distinct request ID. A reservation body follows.

```json
{"request":"example-0001","sku":"FL-01","warehouse":"EAST","quantity":2}
```

Send the identical command and ID to retry. The first accepted call returns 201. A replay returns 200 with the original balance. A conflicting ID or unavailable quantity returns 409. The database write lock covers duplicate detection, conditional allocation and event insert. This verifies SQLite writer serialization only.
