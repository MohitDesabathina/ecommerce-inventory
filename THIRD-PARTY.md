# Components and limits

Application code uses PHP, PDO and browser APIs directly. The catalogue, warehouses, generated orders and benchmark rows are synthetic. Screenshots come from this app using isolated Chrome profiles. The source ZIP excludes binaries, PHP archives, profiles, database files, downloaded caches and test credentials.

| Component | Source and terms | Verification |
|---|---|---|
| PHP 8.4.29 TS VS17 x64 | [Windows PHP](https://windows.php.net/download/), PHP License 3.01. See license.txt and readme-redist-bins.txt in the extracted distribution for its notices. | runtime.windows-x64.lock pins the archive SHA-256. |
| StaticPHP common 8.4.29 for macOS arm64 | [Distribution metadata](https://dl.static-php.dev/v3/php-bin/common/version_84.json). Third-party static build with additional extensions. | Archive SHA-256 verified against metadata. Native dependencies and runtime on Mac remain unverified. |
| SQLite 3.54.1 | [SQLite public domain](https://sqlite.org/copyright.html), exposed by PHP PDO SQLite | Version from the bundled Windows driver. |
| MySQL Community 8.4.13 | [MySQL](https://dev.mysql.com/downloads/mysql/), GPL community distribution. The portable distribution contains its own LICENSE manual. | runtime.mysql-windows-x64.lock records the observed local mysqld.exe digest. This does not authenticate the entire distribution against a publisher checksum. |
| PHPUnit 13.5.7 | [Official PHAR and CycloneDX metadata](https://phar.phpunit.de/), BSD-3-Clause. Embedded Composer components declare MIT or BSD-3-Clause. | phpunit.lock matches the publisher index. The CycloneDX SHA-512 also matches the downloaded file. |
| PowerShell 7, Node 24, Chrome | Host tools for release and browser testing. No distribution in this archive. | Existing local tools, outside application dependencies. |

## Dependency evidence

On 30 December 2026 UTC, tests/audit.ps1 checked the runtime locks and queried the NVD API by CPE. Retained raw results in docs/audit. SQLite and MySQL reported zero matches. PHP returned [CVE-2007-3205](https://nvd.nist.gov/vuln/detail/CVE-2007-3205) on a wildcard PHP CPE. The scanner intentionally exits 1 on any match. The reported one-argument parse_str usage is absent from src and public. The installed function requires two arguments. tests/InventoryTest.php checks both facts. This assessment leaves the record visible and does not establish freedom from vulnerabilities.

tests/audit-phpunit.ps1 queried OSV for 26 Packagist names and versions. All returned empty results. The other nine SBOM entries describe PHP and extensions in the build environment, outside that query. No exhaustive native-library audit has been performed. Raw requests and results are retained separately from the local server logs.
