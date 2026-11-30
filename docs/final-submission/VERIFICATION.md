# BarangGabay final-submission verification

Checked on **30 November 2026**, using PHP 8.2.12, XAMPP MariaDB, and headless Chrome. This records observed results; it is not a guarantee of correctness or a claim of a completed school submission.

## Passed checks

- Default PHPUnit suite: **566 tests, 43,393 assertions**, passed. Unit tests cannot reach the developer's database. Database-dependent tests are grouped separately and their original assertions are retained.
- Extracted-package check: **566 tests, 43,391 assertions**, passed. The payment-asset test verifies that payments remain unconfigured when the personal QR image is intentionally absent; the original asset assertions still run when it is present. The archive builder validates CRC integrity and SHA-256 for every included file.
- **Seven actual HTTP workflow checks passed**: role-specific sign-in; resident denial of admin access; invalid-CSRF rejection; reversible bookmarks; resident feedback and staff reply; free document request, history/queue visibility and duplicate rejection; logout/protected-route redirect. See `WORKFLOW_CHECKS.json`.
- **26 actual browser screenshots**, each with HTTP 200 and no broken images, covering public, resident, administrator and system-administrator interfaces. The assistant screenshot shows the built-in guide with external AI credentials disabled.
- A new isolated database was created from the submitted schema and migrations; the guarded demo seeder created fictional accounts, posts, events, an ordinance PDF, and bundled dictionary entries. Existing databases were not overwritten.
- The public GitHub repository was reachable without authentication and matched the starting local commit `ed852fe76e87ac72d627797e900492ec80d20b94` when checked. Any later publication is recorded separately in the submission status.
- Screenshot PDF: **28 pages**, approximately **4.90 MB**, below the assignment's **7 MB** limit.

## Changes made for reproducible evaluation

- Removed a SQL byte-order mark and made the schema/migration loader tolerate it.
- Replaced a PostgreSQL-only conflict clause in migration 034 with compatible insert-if-missing statements for the MySQL installation path.
- Isolated unit tests from real databases and made PHP subprocess tests use the current PHP binary instead of a Windows-only path.
- Added a separate, guarded database-test bootstrap and fixture setup.
- Restored duplicate-headword validation in the Manobo dictionary and supplied missing dictionary count labels using the existing interface vocabulary.
- Added a local demo configuration, safe seeder, screenshot/PDF tooling, installation guide, and curated archive builder with per-file checksums.

## Remaining limitations

The separate database suite has **four failing legacy assertions in `ManoboHybridTranslatorTest`**. They concern the ambiguous `sed` headword (the importer intentionally skips its conflicting meaning), expected announcement/notice aliases, UI text/casing, and Bisaya-to-Manobo refinement. The repository's language datasets and expected vocabulary need review by an appropriate speaker and reconciliation with these tests. No vocabulary was invented or assertions removed to conceal these failures.

External AI generation, machine translation, email, SMS, speech, social sign-in, live payment transactions and production deployment were **not verified**. The demo clears credentials; no real payment was made. Some database tests exercise network fallback behavior and logged unavailable-provider messages. Screenshots and passing core checks do not certify translation accuracy, real-world effectiveness or every possible workflow.

The ZIP excludes live environment values, database dumps, uploaded resident files, logs, backups, browser profiles and the bundled personal payment QR image. Existing demo defaults remain in the source; configure authorized credentials and payment settings before a real deployment.

## Reproduce checks

From the project root, after installing dependencies (already included in the ZIP):

```powershell
php vendor/bin/phpunit --no-coverage
```

Use a separate local test database for the database suite. These commands write fixtures and must never target real records:

```powershell
$env:BG_TEST_DB_NAME = 'baranggabay_review_test'
$env:BG_TEST_DB_PORT = '3306'
php tests/setup-database.php
php vendor/bin/phpunit -c phpunit.database.xml.dist --no-coverage
```

For the HTTP workflow script, first start a **fresh** demo following `INSTALLATION.md`. Set its URL before running the script:

```powershell
$env:BG_DEMO_URL = 'http://127.0.0.1:8080'
python tools/final-submission/smoke-demo.py
```

The workflow script creates fictional feedback and a free pending request. Use a new demo database for each full run because duplicate-request protection correctly rejects another open request of the same type.
