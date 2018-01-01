# E-commerce Inventory

2018 is a portfolio period. Implementation began 29 December 2026. Scope follows row 03. Local single-operator demo with concurrent requests and seeded synthetic product, warehouse and order IDs. No real customers, payments, external identity, cloud or vendor integrations.

## Acceptance contract

| ID | Workflow and acceptance | Required proof |
|---|---|---|
| I1 | Find a product by exact SKU or barcode with leading zeroes preserved. Show on-hand, reserved and available per warehouse and low-stock flag when available <= reorder point. | Lookup, boundary and escaping tests, keyboard walkthrough |
| I2 | Receive, reserve, release and ship positive integer units. No operation makes reserved negative or greater than on-hand. Every change has one immutable ledger event. | Balance replay, invalid transition, retry and rollback tests |
| I3 | Linearizable allocation of the last unit under competing writers. No partial event on rejection. | Independent connection process barrier, 32 buyers for 7 units on both engines. SQLite alone cannot prove InnoDB locking |
| I4 | Transfer between distinct warehouses with one shared ID and two opposite events. Never transfer held units. | Conservation check and injected second-leg failure |
| I5 | Create purchase orders, receive partially and close exactly at ordered quantity. Prevent overreceipt or duplicate receipt. | Multi-line rollback and receipt replay tests |
| I6 | Local HTTP JSON API and keyboard-usable UI for those workflows. Keep data across restart, support offline use after setup. | Real HTTP tests, copied Unicode path, restart, light and dark screenshots and focus checks |
| I7 | Bounded lock waits, safe handling of malformed input, incompatible or corrupt stores, interrupted commits and missing or modified artifacts. | Contention, corruption hash comparison, kill/reopen and setup tests |

## Components and persistence

Browser → loopback router → command service → PDO → SQLite lite or MySQL 8.4 InnoDB full. Only the service controls transactions. Views read committed state. A product has unique SKU and barcode. Stock is keyed by warehouse and SKU with on-hand, reserved and reorder threshold. Each event has a unique request ID, immutable command body, signed physical and reserved changes, and resulting balances. Replay reconciles both columns. Reservations refer to the original request with outstanding quantity. Purchase lines store ordered and received quantities. Transfer legs share the command record.

GET /api/v1/stock accepts an optional exact q. POST /api/v1/reservations accepts request ID, SKU, warehouse and quantity. Return 201 on creation, 200 for identical retries, 409 on key conflict or shortage, 422 on invalid input, 503 on contention. GET reservations and orders lists open work. POST release, ship, transfer, order and receive use the same prefix and intent header. Never reuse a key with a different body. No identifier interpolation in SQL. Serve only loopback, validate Host and origin, require JSON plus a custom intent header on writes, reject cross-origin preflight, cap request bytes and render labels as text. No secret or body logging.

A conditional stock update and event insert share one write transaction. SQLite uses BEGIN IMMEDIATE with bounded busy timeout and foreign keys. MySQL locks stock keys in canonical order, uses uniqueness for concurrent duplicates and retries the whole transaction only on confirmed rollback. On unknown commit, retry the same ID. Check schema version and integrity before writes. Fail closed on corruption without replacing the file.

## Packaging and measurements

Windows and macOS setup, run and verify scripts. Hash-pinned runtime and dependencies with offline cache. Standalone SQLite default. Full uses MySQL 8.4, optional local container. Tests use temporary synthetic stores. No runtime, cache, ledger, log or secret in deterministic source ZIP. Require SHA-256 manifests before and after clean verification. Never infer Mac runtime or MySQL results from Windows lite.

Target 10,000 SKUs × 4 warehouses, 100,000 movements. Record machine, seed 201803, raw results and nearest-rank p50/p95/p99 for 500 barcode reads (<50 ms p95), 500 durable reservations (<150 ms p95), 100 low-stock pages (<200 ms p95), and 50 startups (<3 s p95). Report rejects separately. Fast under 60 s. Performance, independent review and all acceptance rows gate release.

## Verification matrix

| Requirement | Executed evidence | Boundary |
|---|---|---|
| I1 | tests/reserve.php, InventoryTest.php, keyboard.ps1, browser.ps1 | Exact leading zeroes, threshold equality, SQL-like input, page lookahead and keyboard search. UI uses textContent. No arbitrary catalogue editor. |
| I2 | lifecycle.php, InventoryTest.php, mysql_workflows.php | Partial settlement, replay, restart, immutability and balance checks. Ledger stores deltas and available quantity. |
| I3 | full.php through verify.bat full and tests/mysql.ps1 | Both barriers returned 7 accepted and 25 shortages. One winner for competing release and shipment. |
| I4 | supply.php and mysql_workflows.php | Held stock, conservation, failed second leg and replay. |
| I5 | supply.php, mysql_workflows.php and browser.ps1 | Multi-line rollback, partial receipt, duplicate and closure. |
| I6 | full.php, keyboard.ps1, browser.ps1 and release.ps1 | Local HTTP and restart, original run.bat, two themes, lost receipt, accented paths. Keyboard check covers primary reservation flow. |
| I7 | reserve.php, recovery.php, release.ps1, mysql.ps1 | Lock timeout, unchanged rejected files, interrupted transactions, MySQL restart, cache rejection. No power-loss simulation. |
| Performance | tests/benchmark.php and BENCHMARK.md | Single-process SQLite service. |
| Portability | tests/release.ps1, setup.sh, verify.sh, run.sh | Windows verified. Mac syntax and arm64 archive integrity only. |

## Self-review before implementation

An order receipt and a transfer both increase a location balance but only receipts increase total stock. Use separate event types. Keep accepted results stable across later movements. Reserve by stock key, never against catalogue total. A single-threaded development server cannot demonstrate concurrent allocation, so race tests must bypass HTTP on separate database connections. A static SKU list, a lite pass or a simulated Mac shell cannot close this specification. Implement I1 and reserve/replay first, then remaining transitions, transfers, purchase orders, full engine, failure tests and release checks.
