# BarangGabay

BarangGabay is a PHP/MySQL web application for barangay announcements, events, ordinances, and AI-assisted policy summaries.

## Final project submission

Start with [the installation and demonstration guide](docs/final-submission/INSTALLATION.md).
It explains how to run a separate database with synthetic resident and staff accounts.
The screenshot report is [BarangGabay_System_Screenshots.pdf](docs/final-submission/BarangGabay_System_Screenshots.pdf).
The curated hand-in archive is generated with `python tools/final-submission/package.py`;
it includes installed Composer dependencies and excludes live configuration, database
exports, uploads, and logs. The archive is written to `artifacts/final-submission/`.

## Setup

For the academic demonstration, follow the isolated setup in the guide above.
For a normal installation:

1. Copy `.env.example` to `.env` and fill database and service values.
2. Run `composer install`.
3. Use a new, empty MySQL/MariaDB database. The application initializes its
   schema and applies migrations on first connection. The database user needs
   schema-creation privileges. Do not import `database/schema.sql` into a
   populated database because it drops tables.
4. Configure the web server document root as `public/` and set `APP_URL` to
   the site's actual address.
5. Replace the initial administrator password before deployment.

## Notes

- Use `public/` as the document root to keep configuration outside public access.
- Upload files are saved to `public/uploads`.
- External AI, email, SMS, and payment features require their own configured
  services. The chat assistant also has an offline guide fallback.

## Testing

Run the default suite after installing development dependencies:

```bash
composer install
composer test
```

The default suite cannot access the application database. Database integration
tests use `phpunit.database.xml.dist` with a separate local database ending in
`_test`; see [the verification record](docs/final-submission/VERIFICATION.md).

## Continuous Integration

- A GitHub Actions workflow is configured in `.github/workflows/phpunit.yml`.
- It installs dependencies, strips BOMs, and runs PHPUnit on push / pull request.
