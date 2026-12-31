# Development notes

GitHub records December 30, 2026 (UTC) as the creation date of this repository. Earlier commit dates include reconstructed milestones and cannot establish the original development timeline.

OpenAI Codex assisted with documentation and CI configuration. See the [workflow](.github/workflows/ci.yml) for the checks it runs and [GitHub Actions](https://github.com/MohitDesabathina/ecommerce-inventory/actions/workflows/ci.yml) for results by commit. The [benchmark notes](BENCHMARK.md) describe the available measurements.

## Historical log

The entries below retain the original build notes. Pending tasks, local paths and packaging results reflect those runs. Some referenced files are outside this repository. Follow the [README](README.md) for current instructions.

# App 03 · 29 December 2026

**Verifying.** Windows candidate tested. Independent review pending. The first section records the original SQLite checkpoint. Original implementation, no commit. Row 03 had no app directory at inspection. SPEC.md contains the initial self-review. No independent audit.

## Completed

- Windows app-local PHP 8.4.29 with SHA-256 from https://windows.php.net/downloads/releases/releases.json, TS VS17 x64. The Windows setup scripts check hash and extension availability. Mac scripts currently probe an installed runtime only.
- Strict SQLite schema, per-warehouse positions and immutable opening/reservation events. Conditional writes and accepted-command replay share one BEGIN IMMEDIATE. Exact leading-zero barcode search, low-stock flag, JSON routes and keyboard-native browser controls.
- tests/reserve.php checks rejection cases, location isolation, last unit, retry, reopen, injected event failure rollback and a real competing write lock. tests/full.php uses a 32-process readiness barrier, reconciles events and starts a loopback server twice on separate ports with the same synthetic store.

## Evidence

Commands from this directory. Durations are wall time where measured. These are plain PHP test programs, not PHPUnit test counts.

| Command | Exit | Result |
|---|---|---|
| ./setup.bat | 0 | Official runtime checksum matched, PHP and PDO probe passed. Duration not recorded |
| .tools/php/php.exe -n -d extension_dir=.tools/php/ext -d extension=pdo_sqlite tests/reserve.php | 1 | Before implementation, required Inventory.php missing |
| ./php.bat tests/reserve.php | 0 | Reservation checks passed after implementation |
| ./setup.bat offline | 0 | Existing runtime and cache probe passed. Fresh-cache reconstruction still pending |
| ./verify.bat fast | 0 | 2.220 s, 4 syntax checks and one service test program |
| ./verify.bat full | 0 | 5.636 s, 4 syntax checks, service and integration programs. 32 ready, 7 accepted, 25 shortages, reconciliation PASS. HTTP assets, origin, malformed JSON, size, validation, restart and replay passed |
| Headless Chrome at http://127.0.0.1:18731/ with isolated profile, 1360×1000, 3500 ms virtual time | 0 wrapper | docs/stock.png, visually inspected eight positions and low-stock labels. No browser interaction or screen reader certification. Test server stopped by its PID |

## SQLite workflow checkpoint

Schema v2 and v3 upgrades add immutable movements, reservation balances, purchase lines and multi-leg transactions. Added release, shipment, transfer, orders and partial receipts to the service, HTTP and browser.

- Tests initially exposed missing v1 upgrade and HTTP 404. node --check public/app.js exited 0. ./tests/browser.ps1 initially missed injection due to omitted closing body tag. After targeting the app script, exit 0 in 4.699 s. Two Chrome runs passed barcode, reserve, release, ship, transfer, order, receipt, balance and reset. Focus and scripted clicks only. Inspected docs/stock-light.png and docs/stock-dark.png at 1440×1120. Raw files in .runtime/browser-765e35011ef0458c9cb64f0f0d61cd30.
- ./verify.bat fast exit 0 in 2.923 s then full exit 1 in 5.448 s. Two buyers timed out at BEGIN IMMEDIATE. See .runtime/full-7844d707-14fe-4fb8-a6f5-d4819b38e799.log. Correction 1 staggers acquisition within the 1.5 s budget without retrying transactions.
- ./verify.bat fast exit 0 in 3.097 s, eight syntax checks and three programs. ./verify.bat full exit 0 in 5.609 s, eight syntax checks and four programs. Logs .runtime/fast-7f87f5c4-7ab0-47a9-9c64-2287cfb9b2da.log and .runtime/full-56a75ed5-6d95-42a7-824b-b9dc2643d51e.log. Four further ./php.bat tests/full.php runs exited 0. Each of five runs had 7 accepted, 25 rejections, exactly one settlement winner and passing HTTP checks.

## Recovery checkpoint

./php.bat tests/recovery.php exited 0 in 0.952 s. Four fixtures kept identical SHA-256 after rejection, covering non-database bytes, a foreign schema, a future version and a v1 balance mismatch during migration. Two additional cases terminated a synthetic PHP worker after event insertion before commit, or after commit before acknowledgement. Reopen, reconciliation and same-ID retry passed in both. This covers process termination only. Windows and shell full runners include these tests.

./verify.bat full exited 0 in 6.453 s, nine PHP syntax checks and five test programs. Evidence in .runtime/full-f8cc7be0-9297-4dd3-b527-8220981a5d39.log.

## Stock pages and measurements

Paged stock uses 50 rows plus a lookahead. Destinations are queried independently of the low-stock predicate. node --check public/app.js, ./php.bat tests/full.php and ./tests/browser.ps1 exited 0 in 8.188 s combined. HTTP rejected malformed filters and returned an empty second page on seed data. Two Chrome workflows passed including the equal-threshold low flag. Inspected both docs/filtered-*.png captures.

./php.bat tests/benchmark.php exited 0 in 12.900 s internally. BENCH_MACHINE supplied CPU, OS, RAM and drive via Get-CimInstance. See docs/benchmark-windows.json for all 1,150 samples and nearest-rank percentiles. Seed 201803 added 10,000 SKUs across four warehouses to the eight demo positions. Ledger reconciled at 100,008 events and after 500 writes. No rejects. Windows SQLite service p95 in ms was 0.291 barcode, 13.312 reservation, 19.209 low page and 102.915 startup. Startup measures a fresh connection and first page with warm filesystem cache. Browser, HTTP and process startup are outside this measure.

## InnoDB checkpoint

Added src/mysql.sql, local PDO MySQL adapter and shared conditional writes. Read committed transactions hold request keys, stock updates and settlement locks through commit. Added a Windows portable server harness and reused the same 32-process barrier. ./verify.bat full exited 0 in 6.846 s on SQLite before adding the MySQL harness.

./tests/mysql.ps1 ../../.tools/mysql-8.4 used isolated MySQL Community 8.4.13. First run exit 1 in 8.182 s on monitor PID mismatch. Confirmed test-only child 6648 by unique directory and parent PID, stopped it and disabled the monitor. Second run exit 1 in 9.847 s on SQL error 3813. Moved the receipt constraint to table scope. Third run exit 0 in 9.898 s at .runtime/mysql-0beab6f6a3554304b86d40aa69e3f988. Fresh schema, 32 buyers with 7 accepted and 25 shortages, one of two settlements accepted, barcode, low page, transfer and receipt rollback, replay after reconnect, order closure and reconciliation passed. CIM check returned zero remaining test mysqld processes. Test-only directories contain generated credentials and must remain private. MySQL HTTP and server restart still need coverage.

## Clean Windows checkpoint

Extended InnoDB tests through HTTP, web restart and server termination and restart. ./tests/mysql.ps1 ../../.tools/mysql-8.4 exited 0 in .runtime/mysql-11f4cecac05b47c391650be7a41d329c. The SQLite HTTP and browser tests explicitly select SQLite so an inherited engine setting cannot touch MySQL.

PowerShell 7 ./tests/release.ps1 -Online -MySQLHome ../../.tools/mysql-8.4 failed first in .runtime/release-3737c0d0ba4045938c9b62987898b81a. Online full exit 1 after 53.411 s, accented worker paths were garbled. Correction 1 passes relative paths to PHP children. Offline-only repeat at .runtime/r-eb96718396 passed SQLite and Chrome but MySQL exited 1 in 20.742 s on data path comparison. Correction 2 matches @@server_uuid with the generated data directory's auto.cnf and still checks the server PID.

Repeated original command, exit 0 at .runtime/r-154e1a76bd. See commands.jsonl, stage logs, before.sha256, online-after.sha256, offline-after.sha256, after.sha256, zip.sha256 and stockroom.zip. 43 identical files across original and both copies. ZIP built twice with SHA-256 DC8D1EDDD522B7F35FE56281F2C2B77E5FDF08163F358CE71AB017826FB8651D. This is a checkpoint snapshot before this STATUS update.

- Absent and altered cache expected exits 1 in 439 and 571 ms. Online café setup, fast and full exit 0 in 23185, 2690 and 6158 ms. Offline café freshly extracted from the verified ZIP cache. Setup, fast and full exit 0 in 2725, 2884 and 6241 ms. Each fast had 13 PHP lints and three programs. Each full had 13 lints and five programs.
- Offline copy browser exit 0 in 8375 ms for two themes. MySQL exit 0 in 13025 ms including 32 buyers, two settlers, supply checks, HTTP, web restart and database restart. Uses an existing portable server binary outside the app. No network adapter changes. Loopback only in workflow tests.

## Dependencies and PHPUnit

Added private source notice, THIRD-PARTY.md, BENCHMARK.md, pinned PHPUnit 13.5.7, portable MySQL binary digest, four PHPUnit tests and both platform runners. ./verify.bat full exited 0 in 9.405 s with 14 PHP syntax checks, 4 PHPUnit tests and 132 assertions plus five standalone programs. Replaced deprecated runner option after first pass. Windows setup now requires both cached artifacts offline.

- ./tests/audit.ps1 ../../.tools/mysql-8.4 exited 1 due to one NVD wildcard PHP match CVE-2007-3205. PHP --rf parse_str and the source scan confirm two required parameters and no calls. SQLite and MySQL each returned zero. Raw .runtime/audit-2995b9c5a2984417a8f0319ce7a7ab02, also docs/audit. First probe failed from Windows batch quoting before querying. Corrected with --ri pdo_sqlite.
- ./tests/audit-phpunit.ps1 exited 0 in 0.892 s. After separating PHP platform entries from Composer packages, verified SBOM hash and queried 26 components with zero OSV matches. Raw .runtime/phpunit-audit-75a30143517e471dae9ed7e34ad331db and docs/audit. See THIRD-PARTY.md for coverage limitations.

## Browser and platform checkpoint

- ./tests/keyboard.ps1 exit 0 in 4.128 s, two independent Chrome profiles. Tab focus outlines on navigation, search and row controls. Enter reserved one unit from seven using run.bat, then a fresh launcher and browser still read six. Synthetic SQLite only. Node 24.22.3 drives an isolated Chrome test pipe. No screen-reader claim.
- ./tests/browser.ps1 exit 0 in 4.111 s for two themes. Dropping the first successful reservation response after commit locked further writes. Retry sent identical bytes, got HTTP 200 after the original 201 and left one open hold. Both full workflows continued successfully. Artifacts .runtime/browser-1503e9e08353449e99557431a3cb95f2.
- ./php.bat tests/benchmark.php exit 0 in 10.317 s. See BENCHMARK.md and docs/benchmark-shared.json for all 1150 samples. Zero rejects, p95 0.183 / 11.959 / 13.765 / 70.151 ms for barcode, reserve, low page and warm store open.
- Verified published SHA-256 of StaticPHP common PHP 8.4.29 arm64 tarball. tar.exe -tvf showed one php member. Git Bash --posix -n exited 0 for setup.sh, run.sh and verify.sh. Apple Silicon setup caches and compares the local binary. Intel requires provisioned PHP. macOS is not runtime-verified.

## Expanded Windows release check

PowerShell 7 ./tests/release.ps1 -Online -MySQLHome ../../.tools/mysql-8.4 exited 0. Evidence under .runtime/r-76fb9524bc. Source, extracted online and offline copies and original after verification had identical 61-entry manifests. Manifest SHA-256 6EC00A3B08A823476A42A1C4487181AFE35ED60CD7E3845CC2125D63A8B435B1. Two ZIPs matched 0CD064C6B96B170B31FE09AC28AFA10AABBD31D1D1409F95700BA46CED29C54F before the review documents were added.

| Stage | Exit | ms | Result |
|---|---:|---:|---|
| setup.bat offline missing, modified PHP, modified PHAR | 1 each | 336, 475, 548 | Three expected rejections |
| setup.bat online in online café | 0 | 24071 | Fresh PHP and PHPUnit |
| verify.bat fast then full | 0 each | 4146, 7722 | Online copy |
| setup.bat offline in offline café | 0 | 3566 | Fresh extraction using only cache |
| verify.bat fast then full | 0 each | 4376, 8655 | Offline copy |
| tests/keyboard.ps1 | 0 | 4077 | Two run.bat boots |
| tests/browser.ps1 | 0 | 8519 | Two themes including lost acknowledgement |
| tests/mysql.ps1 | 0 | 13935 | InnoDB race, service, HTTP, restart |

Each fast ran 14 syntax checks, four PHPUnit tests with 132 assertions and three standalone programs. Each full added two standalone programs. Logs, manifests and commands.jsonl are adjacent to the ZIP. The review package has its own commands.jsonl, manifests and zip.sha256 beside stockroom.zip. Use these external results for the final digest and timings to avoid rewriting the measured files.

## Next action

A fresh conversation must review the exact candidate, its evidence and remaining limitations. Do not mark done before an independent PASS. Use the supplied ZIP digest and compare source hashes against the adjacent before.sha256. Preserve local-only handling and do not commit.
