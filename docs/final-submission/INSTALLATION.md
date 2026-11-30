# BarangGabay — installation and demonstration

BarangGabay is a PHP web application for barangay announcements, events,
ordinances, resident services, and administrative management. This hand-in uses
synthetic demonstration records. It does not contain the working installation's
database, resident uploads, credentials, logs, or backups.

## Files to submit

| Requirement shown by the instructor | Prepared item |
| --- | --- |
| PDF — screenshots of the system | `docs/final-submission/BarangGabay_System_Screenshots.pdf` |
| Drive — files and attachments | `artifacts/final-submission/BarangGabay_Final_Project.zip` |
| GitHub — repository for the system, required | `https://github.com/Pethprado/BarangGabay` |

The screenshot PDF must remain below **7 MB**. The archive includes application
source, database schemas and migrations, bundled language datasets and their
source notes, tests, installed PHP dependencies, the screenshot report, and this
guide. Its `PACKAGE_MANIFEST.json` lists the SHA-256 checksum of each included
file. The `.zip.sha256` file beside the ZIP verifies the complete archive.

Before submitting, open the Drive link while signed out and confirm that it
allows viewing/downloading. Use **Share → General access → Anyone with the link
→ Viewer**. Confirm that the GitHub repository opens for the instructor: a
private repository requires the instructor to be a collaborator. File creation
alone does not complete these access checks or submit the school form.

## Run the local demonstration

Use a local computer with PHP **8.2 or later** and MySQL/MariaDB. XAMPP provides
both on Windows. Enable the PHP extensions PDO MySQL, cURL, mbstring, OpenSSL,
GD, and DOM/XML. The prepared ZIP includes `vendor/`; a GitHub checkout instead
requires `composer install` from the project folder.

1. Extract `BarangGabay_Final_Project.zip`. It contains a `BarangGabay` folder.
   Use a new directory; do not extract over an existing working installation.
2. Start **MySQL** in the XAMPP Control Panel. The commands below use the local
   XAMPP development account (`root` with an empty password) on port `3306`.
   They do not use a remote database. If your local database requires other
   credentials, use a separately configured development instance.
3. Open PowerShell in the extracted `BarangGabay` folder. If `php` is not on
   PATH, use `C:\xampp\php\php.exe` in its place.
4. Create the isolated demonstration database:

   ```powershell
   php tools/final-submission/seed-demo.php --database=baranggabay_submission_demo --port=3306 --url=http://127.0.0.1:8080
   ```

   The command refuses a database that already has tables. It accepts only a
   local URL and a database name ending in `_submission_demo`. It creates the
   schema, demo accounts, sample posts, and a clearly marked sample ordinance
   PDF. It never imports the working system's records.

5. Start the demonstration server and keep this terminal open:

   ```powershell
   php -S 127.0.0.1:8080 -t public tools/final-submission/demo-router.php
   ```

6. Open **http://127.0.0.1:8080** in a browser. Use the resident or staff login
   entry as appropriate. Press **Ctrl+C** in PowerShell to stop the server.

The demonstration router selects the isolated database and clears external
service credentials for every request. You do not need to create or change a
`.env` file for this demonstration. The web server serves from `public/`, keeping
configuration and source folders outside its document root.

### Demonstration accounts

All of the following accounts use the password **`DemoOnly@2026`**. These are
local demonstration credentials, not credentials for a deployed system.

| Role | Email |
| --- | --- |
| Verified resident | `resident@example.invalid` |
| Barangay staff | `staff@example.invalid` |
| Barangay administrator | `admin@example.invalid` |
| System administrator | `system@example.invalid` |

Use the resident account to view posts, events, ordinances, notifications,
profile, and document services. Use staff/admin accounts for management pages
and the system administrator account for system administration. Demonstration
records are marked as samples and are not official barangay notices.

### Different ports or a second demo database

For a MySQL instance on port `3307` and a browser port of `8088`:

```powershell
php tools/final-submission/seed-demo.php --database=review_submission_demo --port=3307 --url=http://127.0.0.1:8088
$env:BG_DEMO_DB = 'review_submission_demo'
$env:BG_DEMO_PORT = '3307'
php -S 127.0.0.1:8088 -t public tools/final-submission/demo-router.php
```

The seed URL and server URL must match so that sample document links work.
Choose a new database name if the original demonstration database already
exists. Do not import `database/schema.sql` into a populated database: its
initialization statements drop tables. The legacy `DemoDataSeeder.php`, which
truncates the main tables, and database dumps are absent from the hand-in
archive. Some sample-content tools remain because the application references
them; use the guarded `seed-demo.php` command above for this evaluation.

## Verification

Run the repository's automated test suite from the project root:

```powershell
php vendor/bin/phpunit --no-coverage
```

See [VERIFICATION.md](VERIFICATION.md) for the actual results and limits of the
submission checks. The default suite disables database access. Database tests
use the separate `phpunit.database.xml.dist` configuration, a local database,
and a name ending in `_test`. They write fixtures, so use a fresh disposable
database, never an installation containing real records. The verification
record includes the exact database-test command and any outstanding failures.

To rebuild the archive from the source checkout:

```powershell
python tools/final-submission/package.py --dry-run
python tools/final-submission/package.py
```

The packaging script requires Git and Python 3.9+, preserves application source
bytes, checks the screenshot PDF size, validates archive integrity, and creates
the checksums. It runs from a Git checkout; the ZIP itself does not contain Git
history. `--without-vendor` makes a source-only archive that requires Composer
on the destination computer.

## External services and deployment

Core local pages can be demonstrated without paid provider credentials.
Live AI responses and summaries, SMS, transactional email, social sign-in,
cloud speech, maps, and online payments depend on their configured services
and internet access. These provider transactions are not enabled by the demo
router and are not proved by screenshots. Some browser libraries and fonts
load from CDNs and need an internet connection.

The source contains an existing bundled GCash payee default. The curated ZIP
excludes its personal QR image. Configure your own authorized payment account
before enabling payments; do not use the academic demonstration to send money.
Language datasets include fallback vocabulary and entries requiring local
review; a Manobo/Bisaya screen does not establish verified translation accuracy.

For a normal installation, copy `.env.example` to `.env`, supply your own
database and service settings, use a web server whose document root is
`public/`, and set `APP_URL` to that site's actual address. Keep `.env` out of
Git and shared archives. A fresh normal database creates the source's default
administrator account (`admin@baranggabay.ph`, `Admin@1234`); replace that
password before deployment. Use the separate demo setup above for evaluation.
