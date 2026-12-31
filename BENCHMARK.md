# SQLite service measurements

Run ./php.bat tests/benchmark.php in the application directory. The script generates a new synthetic database and prints its results path. To include machine metadata set BENCH_MACHINE to JSON with the CPU, memory, operating system and disk model. See [raw observations](docs/benchmark-shared.json).

Windows 11 Pro 10.0.26300, i5-12500T (6 cores, 12 threads), 16,451,064 KiB visible RAM, BA HFS512GD9TNG-62A0A drive. PHP 8.4.29 with SQLite 3.54.1. Seed 201803 added 10,000 SKUs at four locations, leaving 40,008 positions and 100,008 events including demo rows. Each timed write commits individually. Counts exclude seed creation. All times in milliseconds, nearest rank.

| Measure | Samples | p50 | p95 | p99 | p95 target | Rejected |
|---|---:|---:|---:|---:|---:|---:|
| Exact barcode | 500 | 0.079 | 0.183 | 0.326 | <50 | 0 |
| Durable reserve | 500 | 9.224 | 11.959 | 15.038 | <150 | 0 |
| Low page with lookahead | 100 | 9.863 | 13.765 | 14.627 | <200 | 0 |
| Open store and first page | 50 | 63.018 | 70.151 | 78.250 | <3000 | 0 |

This run uses the shared transaction code. The [earlier baseline](docs/benchmark-windows.json) predates it. Warm OS cache, one process, one client. Startup includes SQLite quick_check. PHP process launch, HTTP, browser rendering, contention and MySQL are outside these measurements.

The committed JSON is a snapshot. A new run writes `.runtime/bench-*/results.json` in a separate directory.
