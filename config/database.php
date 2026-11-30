<?php
declare(strict_types=1);

if (!function_exists('db')) {
function db(?PDO $setInstance = null): PDO
{
    static $pdo = null;
    if ($setInstance !== null) {
        $pdo = $setInstance;
        return $pdo;
    }
    if ($pdo === null) {
        $host   = (string) env('DB_HOST', '127.0.0.1');
        $port   = (string) env('DB_PORT', '3306');
        $name   = (string) env('DB_NAME', 'baranggabay');
        $user   = (string) env('DB_USER', 'root');
        $pass   = (string) env('DB_PASS', '');
        $driver = 'mysql'; // default; overridden when DATABASE_URL says pgsql

        // Support full connection URLs: DATABASE_URL (Render PostgreSQL/MySQL)
        // or MYSQL_URL (PlanetScale, Railway, etc.)
        $dbUrl  = (string) (env('DATABASE_URL') ?: env('MYSQL_URL', ''));
        $parsed = [];
        if ($dbUrl !== '') {
            $parsed = parse_url($dbUrl) ?: [];
            if (!empty($parsed)) {
                $scheme = strtolower($parsed['scheme'] ?? 'mysql');
                // postgresql:// or postgres:// -> use pgsql PDO driver
                if (in_array($scheme, ['postgresql', 'postgres'], true)) {
                    $driver = 'pgsql';
                    $port   = '5432'; // PostgreSQL default
                }
                $host = $parsed['host'] ?? $host;
                $port = isset($parsed['port']) ? (string) $parsed['port'] : $port;
                $user = isset($parsed['user']) ? urldecode($parsed['user']) : $user;
                $pass = isset($parsed['pass']) ? urldecode($parsed['pass']) : $pass;
                if (!empty($parsed['path'])) {
                    $name = ltrim($parsed['path'], '/');
                }
            }
        }

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        if ($driver === 'mysql') {
            // MySQL SSL support (Render MySQL, PlanetScale, etc.)
            $ssl = env('DB_SSL', false);
            if ($ssl === true || $ssl === 'true' || $ssl === '1'
                || (!empty($parsed['query']) && str_contains((string)($parsed['query'] ?? ''), 'ssl'))
            ) {
                // PHP 8.4 renamed this constant (Pdo\Mysql::…) and 8.5 deprecates
                // the old PDO::MYSQL_… name. Looked up by name so the same code
                // runs on 8.2 (XAMPP, Render) through 8.5 without warnings.
                foreach (['Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT', 'PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT'] as $sslConst) {
                    if (defined($sslConst)) {
                        $options[constant($sslConst)] = false;
                        break;
                    }
                }
            }
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);
        } else {
            // PostgreSQL DSN - sslmode=require for Render
            $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=require', $host, $port, $name);
        }

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
        } catch (PDOException $exception) {
            // MySQL-only: handle "unknown database" by auto-creating it
            if ($driver === 'mysql'
                && (str_contains($exception->getMessage(), 'Unknown database') || $exception->getCode() === '1049')
            ) {
                $pdo = initializeDatabase($host, $port, $name, $user, $pass, $options);
            } else {
                // Connection refused or host unreachable - show clear setup page.
                renderDbConnectionError($host, $exception);
            }
        }

        // The database clock must read Philippine time like PHP does. Render's
        // PostgreSQL runs in UTC, so NOW() / DEFAULT CURRENT_TIMESTAMP were
        // stored 8 hours behind and every "x ago" read 8 hours too old (and
        // scheduled posts went out 8 hours late).
        try {
            $appTz = date_default_timezone_get();
            if ($driver === 'pgsql') {
                $pdo->exec('SET TIME ZONE ' . $pdo->quote($appTz));
            } else {
                $pdo->exec("SET time_zone = '" . (new \DateTime('now', new \DateTimeZone($appTz)))->format('P') . "'");
            }
        } catch (\Throwable $e) {
            error_log('Database time zone note: ' . $e->getMessage());
        }

        // Check if schema needs to be loaded (empty database)
        try {
            if ($driver === 'pgsql') {
                $stmt   = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'users'");
                $exists = (int) ($stmt ? $stmt->fetchColumn() : 0);
                if ($exists === 0) {
                    loadDatabaseSchema($pdo, $driver);
                }
            } else {
                $stmt = $pdo->query("SHOW TABLES LIKE 'users'");
                if ($stmt && $stmt->rowCount() === 0) {
                    loadDatabaseSchema($pdo, $driver);
                }
            }
        } catch (\Throwable $e) {
            error_log('Database schema check warning: ' . $e->getMessage());
        }

        if ($driver === 'pgsql') {
            syncPostgresSchema($pdo);
        } else {
            // Keep an existing database structure in sync with migrations.
            // All migration files use IF NOT EXISTS guards, so re-running is safe.
            runPendingMigrations($pdo, $driver);
        }

        seedAdminUser($pdo, $driver);
    }
    return $pdo;
}
}

/**
 * Synchronize PostgreSQL schema with all required columns, indexes, and tables.
 */
if (!function_exists('syncPostgresSchema')) {
function syncPostgresSchema(PDO $pdo): void
{
    $statements = [
        // 1. Users table columns for 2FA, staff settings, etc.
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_secret VARCHAR(512) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_enabled SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_confirmed_at TIMESTAMP NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS last_seen_at TIMESTAMP NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS designation VARCHAR(100) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS notify_feedback SMALLINT NOT NULL DEFAULT 1",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS notify_registrations SMALLINT NOT NULL DEFAULT 1",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS notify_content SMALLINT NOT NULL DEFAULT 1",

        // 2. Two-Factor Backup Codes table
        "CREATE TABLE IF NOT EXISTS two_factor_backup_codes (
            id SERIAL PRIMARY KEY,
            user_id INT NOT NULL,
            code_hash VARCHAR(255) NOT NULL,
            used_at TIMESTAMP NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )",
        "CREATE INDEX IF NOT EXISTS idx_user_unused ON two_factor_backup_codes (user_id, used_at)",

        // 3. Document Requests table
        "CREATE TABLE IF NOT EXISTS document_requests (
            id SERIAL PRIMARY KEY,
            reference_no VARCHAR(30) NOT NULL UNIQUE,
            user_id INT NOT NULL,
            document_type VARCHAR(60) NOT NULL,
            purpose VARCHAR(255) NOT NULL,
            notes TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            delivery_method VARCHAR(20) NOT NULL DEFAULT 'pickup',
            staff_note TEXT NULL,
            document_file_url VARCHAR(500) NULL,
            document_file_name VARCHAR(255) NULL,
            document_file_type VARCHAR(100) NULL,
            document_file_size INT NULL,
            document_uploaded_at TIMESTAMP NULL,
            document_uploaded_by INT NULL,
            handled_by INT NULL,
            requested_at TIMESTAMP NOT NULL DEFAULT NOW(),
            ready_at TIMESTAMP NULL,
            released_at TIMESTAMP NULL,
            completed_at TIMESTAMP NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (handled_by) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (document_uploaded_by) REFERENCES users(id) ON DELETE SET NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_dr_status ON document_requests(status)",
        "CREATE INDEX IF NOT EXISTS idx_dr_user ON document_requests(user_id)",
        "CREATE INDEX IF NOT EXISTS idx_dr_delivery ON document_requests(delivery_method)",

        // 4. Evacuation Centers table
        "CREATE TABLE IF NOT EXISTS evacuation_centers (
            id SERIAL PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            purok VARCHAR(50) NULL,
            address VARCHAR(255) NULL,
            latitude DECIMAL(10,7) NULL,
            longitude DECIMAL(10,7) NULL,
            capacity INT NULL,
            contact_person VARCHAR(120) NULL,
            contact_phone VARCHAR(30) NULL,
            is_active SMALLINT NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "CREATE INDEX IF NOT EXISTS idx_ec_purok ON evacuation_centers(purok)",
        "CREATE INDEX IF NOT EXISTS idx_ec_active ON evacuation_centers(is_active)",

        // 5. Safety Check-ins table
        "CREATE TABLE IF NOT EXISTS safety_checkins (
            id SERIAL PRIMARY KEY,
            advisory_id INT NOT NULL,
            user_id INT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'safe',
            purok VARCHAR(50) NULL,
            note VARCHAR(255) NULL,
            checked_in_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
            UNIQUE (advisory_id, user_id),
            FOREIGN KEY (advisory_id) REFERENCES announcements(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )",
        "CREATE INDEX IF NOT EXISTS idx_sc_status ON safety_checkins(status)",

        // 6. Announcements columns
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS target_purok VARCHAR(50) NULL",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS asks_safety_checkin SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS source_lang VARCHAR(10) NOT NULL DEFAULT 'fil'",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS title_fil VARCHAR(500) NULL",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS body_fil TEXT NULL",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS fil_is_auto SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS en_is_auto SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS manobo_is_auto SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS en_review_state VARCHAR(20) NOT NULL DEFAULT 'none'",
        // Publish dispatch (MySQL migrations 019/020). Without these every
        // "publish now" threw in ScheduledPublisher after the post was saved.
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS notified_at TIMESTAMP NULL",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS notify_sms SMALLINT NOT NULL DEFAULT 1",
        "CREATE INDEX IF NOT EXISTS idx_due_for_publishing ON announcements (notified_at, published_at)",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS email_verified SMALLINT NOT NULL DEFAULT 0",

        // 7. Events columns
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS target_purok VARCHAR(50) NULL",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS source_lang VARCHAR(10) NOT NULL DEFAULT 'fil'",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS title_fil VARCHAR(500) NULL",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS description_fil TEXT NULL",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS fil_is_auto SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS en_is_auto SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS manobo_is_auto SMALLINT NOT NULL DEFAULT 0",

        // 8. Ordinances columns
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS source_lang VARCHAR(10) NOT NULL DEFAULT 'fil'",
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS title_fil VARCHAR(500) NULL",
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS description_fil TEXT NULL",
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS fil_is_auto SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS en_is_auto SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS manobo_is_auto SMALLINT NOT NULL DEFAULT 0",

        // Social media links on posts (SourceLink). source_meta is the stored
        // preview, so a resident's page never fetches one.
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS source_url VARCHAR(500) NULL",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS source_platform VARCHAR(20) NULL",
        "ALTER TABLE announcements ADD COLUMN IF NOT EXISTS source_meta TEXT NULL",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS source_url VARCHAR(500) NULL",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS source_platform VARCHAR(20) NULL",
        "ALTER TABLE events ADD COLUMN IF NOT EXISTS source_meta TEXT NULL",
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS source_url VARCHAR(500) NULL",
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS source_platform VARCHAR(20) NULL",
        "ALTER TABLE ordinances ADD COLUMN IF NOT EXISTS source_meta TEXT NULL",

        // 9. Disable 2FA system-wide
        "UPDATE users SET totp_enabled = 0, totp_secret = NULL, totp_confirmed_at = NULL",
        "CREATE TABLE IF NOT EXISTS settings (
            id SERIAL PRIMARY KEY,
            setting_key VARCHAR(100) NOT NULL UNIQUE,
            setting_value TEXT NULL,
            value_type VARCHAR(20) NOT NULL DEFAULT 'string',
            updated_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "INSERT INTO settings (setting_key, setting_value, value_type) VALUES
            ('twofa_required_roles', '', 'string'),
            ('twofa_enabled', '0', 'bool')
         ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value",

        // 10. Error logs columns
        "ALTER TABLE error_logs ADD COLUMN IF NOT EXISTS method VARCHAR(10) NULL",
        "ALTER TABLE error_logs ADD COLUMN IF NOT EXISTS route VARCHAR(500) NULL",

        // 11. Manobo Dictionary Import History
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS import_batch_id VARCHAR(100) NULL",
        "CREATE TABLE IF NOT EXISTS dictionary_imports (
            id SERIAL PRIMARY KEY,
            import_batch_id VARCHAR(100) NOT NULL UNIQUE,
            filename VARCHAR(255) NOT NULL,
            file_type VARCHAR(20) NOT NULL DEFAULT 'doc',
            total_extracted INT NOT NULL DEFAULT 0,
            total_approved INT NOT NULL DEFAULT 0,
            total_duplicates INT NOT NULL DEFAULT 0,
            total_flagged INT NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'completed',
            uploaded_by INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            undone_at TIMESTAMP NULL DEFAULT NULL,
            FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
        )",
        "ALTER TABLE error_logs ADD COLUMN IF NOT EXISTS user_id INT NULL",
        "ALTER TABLE error_logs ADD COLUMN IF NOT EXISTS ip_address VARCHAR(45) NULL",
        "ALTER TABLE error_logs ADD COLUMN IF NOT EXISTS user_agent VARCHAR(500) NULL",
        "ALTER TABLE error_logs ADD COLUMN IF NOT EXISTS resolved_at TIMESTAMP NULL",

        // 11. User Sessions columns and unique index
        "ALTER TABLE user_sessions ADD COLUMN IF NOT EXISTS session_hash CHAR(64) NULL",
        "ALTER TABLE user_sessions ADD COLUMN IF NOT EXISTS login_at TIMESTAMP NOT NULL DEFAULT NOW()",
        "ALTER TABLE user_sessions ADD COLUMN IF NOT EXISTS last_seen_at TIMESTAMP NOT NULL DEFAULT NOW()",
        "ALTER TABLE user_sessions ADD COLUMN IF NOT EXISTS logout_at TIMESTAMP NULL",
        "CREATE UNIQUE INDEX IF NOT EXISTS uniq_session_hash ON user_sessions(session_hash)",

        // 12. Login Attempts columns
        "ALTER TABLE login_attempts ADD COLUMN IF NOT EXISTS successful SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE login_attempts ADD COLUMN IF NOT EXISTS reason VARCHAR(50) NULL",
        "ALTER TABLE login_attempts ADD COLUMN IF NOT EXISTS user_agent VARCHAR(500) NULL",
        "UPDATE login_attempts SET successful = success WHERE successful = 0 AND success = 1",

        // 13. Voice Training & Dataset Management
        "CREATE TABLE IF NOT EXISTS voice_samples (
            id SERIAL PRIMARY KEY,
            language VARCHAR(10) NOT NULL DEFAULT 'msm',
            text VARCHAR(500) NOT NULL,
            normalized_text VARCHAR(500) NOT NULL,
            dictionary_entry_id INT NULL,
            audio_url VARCHAR(500) NOT NULL,
            audio_storage_key VARCHAR(255) NULL,
            speaker_label VARCHAR(100) NULL,
            voice_type VARCHAR(50) NOT NULL DEFAULT 'community',
            sample_type VARCHAR(50) NOT NULL DEFAULT 'word',
            status VARCHAR(20) NOT NULL DEFAULT 'approved',
            duration FLOAT NULL,
            mime_type VARCHAR(50) NULL,
            file_size INT NULL,
            notes TEXT NULL,
            created_by INT NULL,
            approved_by INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "CREATE TABLE IF NOT EXISTS voice_profiles (
            id SERIAL PRIMARY KEY,
            language VARCHAR(10) NOT NULL UNIQUE,
            name VARCHAR(100) NOT NULL,
            provider VARCHAR(50) NOT NULL DEFAULT 'dataset',
            provider_voice_id VARCHAR(100) NULL,
            fallback_voice VARCHAR(100) NULL,
            speaking_rate FLOAT NOT NULL DEFAULT 0.95,
            is_active SMALLINT NOT NULL DEFAULT 1,
            description TEXT NULL,
            updated_by INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        // Columns VoiceSample::create() writes. Missing content_type/content_id
        // made every dataset save fail on production.
        "ALTER TABLE voice_samples ADD COLUMN IF NOT EXISTS content_type VARCHAR(50) NULL",
        "ALTER TABLE voice_samples ADD COLUMN IF NOT EXISTS content_id INT NULL",
        "ALTER TABLE voice_samples ADD COLUMN IF NOT EXISTS translation VARCHAR(500) NULL",
        "ALTER TABLE voice_samples ADD COLUMN IF NOT EXISTS profile_id INT NULL",
        "ALTER TABLE voice_samples ADD COLUMN IF NOT EXISTS approved_at TIMESTAMP NULL",
        "CREATE INDEX IF NOT EXISTS idx_vs_lang_status_norm ON voice_samples (language, status, normalized_text)",
        "CREATE INDEX IF NOT EXISTS idx_vs_dict ON voice_samples (dictionary_entry_id)",
        // Audio bytes live in the database: Render's disk is wiped on restart.
        "CREATE TABLE IF NOT EXISTS voice_sample_audio (
            sample_id INT NOT NULL PRIMARY KEY,
            mime_type VARCHAR(60) NOT NULL,
            byte_size INT NOT NULL,
            audio_data BYTEA NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "CREATE TABLE IF NOT EXISTS voice_word_usage (
            id SERIAL PRIMARY KEY,
            language VARCHAR(10) NOT NULL,
            normalized_text VARCHAR(191) NOT NULL,
            content_type VARCHAR(20) NOT NULL,
            content_id INT NOT NULL DEFAULT 0,
            occurrences INT NOT NULL DEFAULT 1,
            last_seen_at TIMESTAMP NOT NULL DEFAULT NOW(),
            UNIQUE (language, normalized_text, content_type, content_id)
        )",
        "CREATE INDEX IF NOT EXISTS idx_vwu_content ON voice_word_usage (content_type, content_id)",
        // Remember-me tokens, password resets, resident bookmarks.
        "CREATE TABLE IF NOT EXISTS remember_tokens (
            id SERIAL PRIMARY KEY,
            user_id INT NOT NULL,
            selector CHAR(18) NOT NULL UNIQUE,
            validator_hash CHAR(64) NOT NULL,
            user_agent VARCHAR(255) NULL,
            expires_at TIMESTAMP NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "CREATE INDEX IF NOT EXISTS idx_remember_user ON remember_tokens (user_id)",
        "CREATE TABLE IF NOT EXISTS password_resets (
            id SERIAL PRIMARY KEY,
            user_id INT NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            requested_ip VARCHAR(45) NULL,
            expires_at TIMESTAMP NOT NULL,
            used_at TIMESTAMP NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "CREATE INDEX IF NOT EXISTS idx_reset_user ON password_resets (user_id)",
        "CREATE TABLE IF NOT EXISTS bookmarks (
            id SERIAL PRIMARY KEY,
            user_id INT NOT NULL,
            content_type VARCHAR(20) NOT NULL,
            content_id INT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            UNIQUE (user_id, content_type, content_id)
        )",

        // 13. MySQL Compatibility Functions for PostgreSQL
        "CREATE OR REPLACE FUNCTION date_sub(ts timestamp with time zone, iv interval)
         RETURNS timestamp with time zone AS $$ SELECT ts - iv; $$ LANGUAGE sql IMMUTABLE",
        "CREATE OR REPLACE FUNCTION date_sub(ts timestamp without time zone, iv interval)
         RETURNS timestamp without time zone AS $$ SELECT ts - iv; $$ LANGUAGE sql IMMUTABLE",
        "CREATE OR REPLACE FUNCTION date_add(ts timestamp with time zone, iv interval)
         RETURNS timestamp with time zone AS $$ SELECT ts + iv; $$ LANGUAGE sql IMMUTABLE",
        "CREATE OR REPLACE FUNCTION date_add(ts timestamp without time zone, iv interval)
         RETURNS timestamp without time zone AS $$ SELECT ts + iv; $$ LANGUAGE sql IMMUTABLE",
        "CREATE OR REPLACE FUNCTION curdate()
         RETURNS date AS $$ SELECT CURRENT_DATE; $$ LANGUAGE sql STABLE",
        "CREATE OR REPLACE FUNCTION timestampdiff(unit text, ts1 timestamp, ts2 timestamp)
         RETURNS integer AS $$
         BEGIN
             unit := lower(unit);
             IF unit = 'second' THEN RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)));
             ELSIF unit = 'minute' THEN RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)) / 60);
             ELSIF unit = 'hour' THEN RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)) / 3600);
             ELSIF unit = 'day' THEN RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)) / 86400);
             ELSE RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)) / 60);
             END IF;
         END;
         $$ LANGUAGE plpgsql IMMUTABLE",
        "CREATE OR REPLACE FUNCTION timestampdiff(unit text, ts1 timestamp with time zone, ts2 timestamp with time zone)
         RETURNS integer AS $$
         BEGIN
             unit := lower(unit);
             IF unit = 'second' THEN RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)));
             ELSIF unit = 'minute' THEN RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)) / 60);
             ELSIF unit = 'hour' THEN RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)) / 3600);
             ELSIF unit = 'day' THEN RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)) / 86400);
             ELSE RETURN FLOOR(EXTRACT(EPOCH FROM (ts2 - ts1)) / 60);
             END IF;
         END;
         $$ LANGUAGE plpgsql IMMUTABLE",
        "CREATE OR REPLACE FUNCTION date_format(ts timestamp without time zone, fmt text)
         RETURNS text AS $$
         DECLARE pg_fmt text;
         BEGIN
             pg_fmt := replace(fmt, '%Y', 'YYYY');
             pg_fmt := replace(pg_fmt, '%y', 'YY');
             pg_fmt := replace(pg_fmt, '%m', 'MM');
             pg_fmt := replace(pg_fmt, '%d', 'DD');
             pg_fmt := replace(pg_fmt, '%H', 'HH24');
             pg_fmt := replace(pg_fmt, '%i', 'MI');
             pg_fmt := replace(pg_fmt, '%s', 'SS');
             RETURN to_char(ts, pg_fmt);
         END;
         $$ LANGUAGE plpgsql IMMUTABLE",
        "CREATE OR REPLACE FUNCTION date_format(ts timestamp with time zone, fmt text)
         RETURNS text AS $$
         DECLARE pg_fmt text;
         BEGIN
             pg_fmt := replace(fmt, '%Y', 'YYYY');
             pg_fmt := replace(pg_fmt, '%y', 'YY');
             pg_fmt := replace(pg_fmt, '%m', 'MM');
             pg_fmt := replace(pg_fmt, '%d', 'DD');
             pg_fmt := replace(pg_fmt, '%H', 'HH24');
             pg_fmt := replace(pg_fmt, '%i', 'MI');
             pg_fmt := replace(pg_fmt, '%s', 'SS');
             RETURN to_char(ts, pg_fmt);
         END;
         $$ LANGUAGE plpgsql IMMUTABLE",
        "CREATE OR REPLACE FUNCTION field(val anyelement, VARIADIC vals anyarray)
         RETURNS integer AS $$
         SELECT COALESCE((
             SELECT i FROM generate_subscripts(vals, 1) g(i)
             WHERE vals[i] = val
             LIMIT 1
         ), 0);
         $$ LANGUAGE sql IMMUTABLE",

        // 14. Manobo Dictionary columns for Hybrid Translator
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS bisaya VARCHAR(255) NULL",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS normalized_tagalog VARCHAR(255) NULL",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS normalized_english VARCHAR(255) NULL",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS normalized_bisaya VARCHAR(255) NULL",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS type VARCHAR(30) NOT NULL DEFAULT 'word'",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS priority INT NOT NULL DEFAULT 0",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS source_page INT NULL",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS review_status VARCHAR(30) NOT NULL DEFAULT 'approved'",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS needs_review SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS aliases TEXT NULL",
        "ALTER TABLE manobo_dictionary ADD COLUMN IF NOT EXISTS archived_at TIMESTAMP NULL",

        // 15. Translation Cache table
        "CREATE TABLE IF NOT EXISTS translation_cache (
            id SERIAL PRIMARY KEY,
            source_text_hash CHAR(64) NOT NULL,
            source_lang VARCHAR(10) NOT NULL DEFAULT 'fil',
            target_lang VARCHAR(10) NOT NULL DEFAULT 'msm',
            dictionary_version INT NOT NULL DEFAULT 1,
            translated_text TEXT NOT NULL,
            provenance_json TEXT NULL,
            manobo_matches INT NOT NULL DEFAULT 0,
            bisaya_fallbacks INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
            UNIQUE (source_text_hash, source_lang, target_lang, dictionary_version)
        )",
        "CREATE INDEX IF NOT EXISTS idx_tc_hash ON translation_cache(source_text_hash)",

        // Trash for announcements, events and ordinances (migration 2026_10_13_000003).
        "CREATE TABLE IF NOT EXISTS post_trash (
            id SERIAL PRIMARY KEY,
            content_type VARCHAR(20) NOT NULL,
            content_id INT NOT NULL,
            title VARCHAR(500) NOT NULL,
            author_id INT NULL,
            snapshot TEXT NOT NULL,
            deleted_by INT NULL,
            deleted_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "CREATE INDEX IF NOT EXISTS idx_trash_type ON post_trash(content_type)",
        "CREATE INDEX IF NOT EXISTS idx_trash_author ON post_trash(author_id)",
        "CREATE INDEX IF NOT EXISTS idx_trash_deleted ON post_trash(deleted_at)",

        // 16. Manobo Missing Concepts table
        "CREATE TABLE IF NOT EXISTS manobo_missing_concepts (
            id SERIAL PRIMARY KEY,
            concept VARCHAR(255) NOT NULL,
            source_lang VARCHAR(10) NOT NULL DEFAULT 'tl',
            bisaya_fallback VARCHAR(255) NULL,
            usage_count INT NOT NULL DEFAULT 1,
            first_seen_at TIMESTAMP NOT NULL DEFAULT NOW(),
            last_seen_at TIMESTAMP NOT NULL DEFAULT NOW(),
            review_status VARCHAR(30) NOT NULL DEFAULT 'pending',
            notes TEXT NULL,
            UNIQUE (concept, source_lang)
        )",
        "CREATE INDEX IF NOT EXISTS idx_mc_status ON manobo_missing_concepts(review_status)",

        // 17. Digital Document Requests columns and tables
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS delivery_method VARCHAR(20) NOT NULL DEFAULT 'pickup'",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS document_file_url VARCHAR(500) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS document_file_name VARCHAR(255) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS document_file_type VARCHAR(100) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS document_file_size INT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS document_uploaded_at TIMESTAMP NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS document_uploaded_by INT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS completed_at TIMESTAMP NULL",
        "CREATE INDEX IF NOT EXISTS idx_dr_delivery ON document_requests(delivery_method)",

        "CREATE TABLE IF NOT EXISTS document_request_files (
            id SERIAL PRIMARY KEY,
            request_id INT NOT NULL UNIQUE,
            file_name VARCHAR(255) NOT NULL,
            file_type VARCHAR(100) NOT NULL,
            file_size INT NOT NULL,
            file_data BYTEA NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
            FOREIGN KEY (request_id) REFERENCES document_requests(id) ON DELETE CASCADE
        )",
        "CREATE INDEX IF NOT EXISTS idx_drf_request_id ON document_request_files(request_id)",

        "CREATE TABLE IF NOT EXISTS document_request_logs (
            id SERIAL PRIMARY KEY,
            request_id INT NOT NULL,
            user_id INT NULL,
            action VARCHAR(50) NOT NULL,
            old_status VARCHAR(30) NULL,
            new_status VARCHAR(30) NULL,
            details TEXT NULL,
            ip_address VARCHAR(45) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            FOREIGN KEY (request_id) REFERENCES document_requests(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_drl_req ON document_request_logs(request_id)",
        "CREATE INDEX IF NOT EXISTS idx_drl_action ON document_request_logs(action)",

        // 18. Document Payment System
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS payment_method VARCHAR(30) NOT NULL DEFAULT 'free'",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS payment_status VARCHAR(40) NOT NULL DEFAULT 'FREE'",
        // The resident's check of the proof copy (2026_11_10_000001).
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS resident_check VARCHAR(20) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS resident_check_note TEXT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS resident_checked_at TIMESTAMP NULL",
        // Typed requests + the resident/staff message thread (2026_11_10_000002).
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS request_details TEXT NULL",
        "CREATE TABLE IF NOT EXISTS document_request_messages (
            id SERIAL PRIMARY KEY,
            request_id INT NOT NULL,
            user_id INT NULL,
            sender_role VARCHAR(20) NOT NULL DEFAULT 'resident',
            message TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "CREATE INDEX IF NOT EXISTS idx_drm_request ON document_request_messages (request_id, id)",
        // Online payment removed from document requests: anything still
        // waiting for it goes to staff review, fee paid at the hall. Replay-
        // safe — nothing creates 'awaiting_payment' any more. Same as
        // database/migrations/2026_10_22_000001_documents_no_online_payment.sql.
        "UPDATE document_requests
            SET payment_method = CASE WHEN fee_amount > 0 THEN 'pickup' ELSE payment_method END,
                payment_status = CASE
                    WHEN fee_amount > 0 AND payment_status NOT IN ('PAID', 'PAID_VERIFIED', 'PAID_AT_PICKUP', 'WAIVED', 'FREE', 'NOT_REQUIRED')
                    THEN 'PAY_AT_PICKUP' ELSE payment_status END,
                status = 'pending_review',
                updated_at = NOW()
          WHERE status = 'awaiting_payment'",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS payment_id INT NULL",

        // 18d. Automatic hazard monitoring (App\Services\HazardMonitor)
        "CREATE TABLE IF NOT EXISTS hazard_alerts (
            id SERIAL PRIMARY KEY,
            source VARCHAR(20) NOT NULL,
            external_id VARCHAR(120) NOT NULL,
            level VARCHAR(10) NOT NULL,
            title VARCHAR(255) NOT NULL,
            summary TEXT NOT NULL,
            summary_fil TEXT NULL,
            data TEXT NULL,
            announcement_id INT NULL,
            detected_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
            expires_at TIMESTAMP NULL,
            resolved_at TIMESTAMP NULL,
            UNIQUE (source, external_id)
        )",
        "CREATE INDEX IF NOT EXISTS idx_hazard_active ON hazard_alerts(resolved_at, expires_at)",

        // 18c. PHP sessions in the database (App\Services\DbSessionHandler)
        "CREATE TABLE IF NOT EXISTS php_sessions (
            id VARCHAR(128) NOT NULL PRIMARY KEY,
            data TEXT NOT NULL,
            last_activity BIGINT NOT NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_php_sessions_activity ON php_sessions(last_activity)",

        // 18e. Database copy of uploads (App\Services\UploadStore): the disk is wiped on deploy
        "CREATE TABLE IF NOT EXISTS uploaded_files (
            id SERIAL PRIMARY KEY,
            path VARCHAR(255) NOT NULL UNIQUE,
            mime VARCHAR(100) NOT NULL,
            size INT NOT NULL,
            data TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        )",

        // 18b. Document templates: business permit, O.R./permit numbers, print queue, revocation
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS business_name VARCHAR(200) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS business_type VARCHAR(120) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS business_address VARCHAR(255) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS or_number VARCHAR(40) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS permit_no VARCHAR(40) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS valid_until DATE NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS print_requested_at TIMESTAMP NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS printed_at TIMESTAMP NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS printed_by INT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS revoked_at TIMESTAMP NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS revoked_by INT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS revoke_reason VARCHAR(255) NULL",

        "CREATE TABLE IF NOT EXISTS document_fees (
            id SERIAL PRIMARY KEY,
            document_type VARCHAR(60) NOT NULL UNIQUE,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            is_free SMALLINT NOT NULL DEFAULT 0,
            is_active SMALLINT NOT NULL DEFAULT 1,
            updated_by INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",

        "INSERT INTO document_fees (document_type, amount, is_free, is_active, created_at, updated_at)
         VALUES 
             ('clearance', 50.00, 0, 1, NOW(), NOW()),
             ('residency', 30.00, 0, 1, NOW(), NOW()),
             ('indigency', 0.00, 1, 1, NOW(), NOW()),
             ('business', 100.00, 0, 1, NOW(), NOW()),
             ('other', 50.00, 0, 1, NOW(), NOW())
         ON CONFLICT (document_type) DO NOTHING",

        "CREATE TABLE IF NOT EXISTS gcash_accounts (
            id SERIAL PRIMARY KEY,
            account_name VARCHAR(120) NOT NULL,
            mobile_number VARCHAR(30) NOT NULL,
            qr_image_data TEXT NULL,
            qr_mime_type VARCHAR(50) NULL,
            description VARCHAR(255) NULL,
            is_default SMALLINT NOT NULL DEFAULT 0,
            is_active SMALLINT NOT NULL DEFAULT 1,
            created_by INT NULL,
            updated_by INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",

        "INSERT INTO gcash_accounts (account_name, mobile_number, description, is_default, is_active, created_at, updated_at)
         SELECT 'Barangay Bayogo Official', '0954 296 8658', 'Official Barangay Treasurer GCash Account', 1, 1, NOW(), NOW()
         WHERE NOT EXISTS (SELECT 1 FROM gcash_accounts LIMIT 1)",

        "CREATE TABLE IF NOT EXISTS document_payments (
            id SERIAL PRIMARY KEY,
            payment_ref VARCHAR(50) NOT NULL UNIQUE,
            request_id INT NOT NULL,
            user_id INT NOT NULL,
            document_type VARCHAR(60) NOT NULL,
            amount_due DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            amount_reported DECIMAL(10,2) NULL,
            payment_method VARCHAR(30) NOT NULL DEFAULT 'gcash',
            gcash_account_id INT NULL,
            gcash_reference_no VARCHAR(100) NULL,
            payment_status VARCHAR(40) NOT NULL DEFAULT 'UNPAID',
            receipt_file_name VARCHAR(255) NULL,
            receipt_mime VARCHAR(100) NULL,
            receipt_size INT NULL,
            receipt_file_data TEXT NULL,
            receipt_file_hash VARCHAR(64) NULL,
            rejection_reason VARCHAR(255) NULL,
            rejection_note TEXT NULL,
            waiver_reason TEXT NULL,
            refund_reason TEXT NULL,
            notes TEXT NULL,
            verified_by INT NULL,
            verified_at TIMESTAMP NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
            FOREIGN KEY (request_id) REFERENCES document_requests(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )",
        "CREATE INDEX IF NOT EXISTS idx_dp_request ON document_payments(request_id)",
        "CREATE INDEX IF NOT EXISTS idx_dp_user ON document_payments(user_id)",
        "CREATE INDEX IF NOT EXISTS idx_dp_status ON document_payments(payment_status)",
        "CREATE INDEX IF NOT EXISTS idx_dp_hash ON document_payments(receipt_file_hash)",

        // 19. PayPal Checkout Integration columns and indexes
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS provider VARCHAR(30) NOT NULL DEFAULT 'manual'",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS currency VARCHAR(10) NOT NULL DEFAULT 'PHP'",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paypal_order_id VARCHAR(100) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paypal_capture_id VARCHAR(100) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paypal_payer_id VARCHAR(100) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paypal_payer_email VARCHAR(255) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paypal_raw_response TEXT NULL",
        "CREATE INDEX IF NOT EXISTS idx_dp_paypal_order ON document_payments(paypal_order_id)",
        "CREATE INDEX IF NOT EXISTS idx_dp_paypal_capture ON document_payments(paypal_capture_id)",

        "CREATE TABLE IF NOT EXISTS payment_webhook_events (
            id SERIAL PRIMARY KEY,
            event_id VARCHAR(100) NOT NULL UNIQUE,
            event_type VARCHAR(100) NOT NULL,
            provider VARCHAR(30) NOT NULL DEFAULT 'paypal',
            resource_id VARCHAR(100) NULL,
            payload TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )",
        "CREATE INDEX IF NOT EXISTS idx_pwe_event_id ON payment_webhook_events(event_id)",

        "CREATE TABLE IF NOT EXISTS payment_audit_logs (
            id SERIAL PRIMARY KEY,
            payment_id INT NULL,
            request_id INT NOT NULL,
            user_id INT NULL,
            action VARCHAR(60) NOT NULL,
            old_status VARCHAR(40) NULL,
            new_status VARCHAR(40) NULL,
            details TEXT NULL,
            ip_address VARCHAR(45) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            FOREIGN KEY (request_id) REFERENCES document_requests(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_pal_payment ON payment_audit_logs(payment_id)",
        "CREATE INDEX IF NOT EXISTS idx_pal_request ON payment_audit_logs(request_id)",
        "CREATE INDEX IF NOT EXISTS idx_pal_action ON payment_audit_logs(action)",

        // 18. Feedback Messages table (migration 006 uses MySQL-only syntax that fails on PostgreSQL)
        "CREATE TABLE IF NOT EXISTS feedback_messages (
            id SERIAL PRIMARY KEY,
            feedback_id INT NOT NULL,
            sender_id INT NOT NULL,
            sender_role VARCHAR(20) NOT NULL,
            message TEXT NOT NULL,
            read_by_resident SMALLINT NOT NULL DEFAULT 0,
            read_by_staff SMALLINT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            FOREIGN KEY (feedback_id) REFERENCES feedbacks(id) ON DELETE CASCADE,
            FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE
        )",
        "CREATE INDEX IF NOT EXISTS idx_fm_feedback_id ON feedback_messages(feedback_id)",
        // 20. Document System Upgrade (Profile fields, profile update requests, document sequences)
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS first_name VARCHAR(100) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS middle_name VARCHAR(100) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS last_name VARCHAR(100) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS suffix VARCHAR(20) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS date_of_birth DATE NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS sex VARCHAR(20) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS civil_status VARCHAR(30) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS house_no VARCHAR(100) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS street VARCHAR(100) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS purok VARCHAR(100) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS barangay VARCHAR(100) NULL DEFAULT 'Bayogo'",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS city VARCHAR(100) NULL DEFAULT 'Madrid'",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS province VARCHAR(100) NULL DEFAULT 'Surigao del Sur'",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS household_no VARCHAR(50) NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS is_household_head SMALLINT NOT NULL DEFAULT 0",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS head_relationship VARCHAR(50) NULL",
        // Resident Trash (App\Models\ResidentTrash)
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS deleted_at TIMESTAMP NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS deleted_by INT NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS deleted_prev_status VARCHAR(20) NULL",

        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS certificate_no VARCHAR(50) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS issued_at TIMESTAMP NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS issued_by INT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS claimed_at TIMESTAMP NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS claimed_by INT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS delivery_address TEXT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS delivery_status VARCHAR(40) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS dispatched_at TIMESTAMP NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS delivered_at TIMESTAMP NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS delivered_by VARCHAR(120) NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS requirements_submitted TEXT NULL",
        "ALTER TABLE document_requests ADD COLUMN IF NOT EXISTS admin_remarks TEXT NULL",

        "CREATE TABLE IF NOT EXISTS document_sequences (
            id SERIAL PRIMARY KEY,
            doc_prefix VARCHAR(20) NOT NULL,
            doc_year INT NOT NULL,
            last_number INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
            UNIQUE (doc_prefix, doc_year)
        )",

        "CREATE TABLE IF NOT EXISTS profile_update_requests (
            id SERIAL PRIMARY KEY,
            user_id INT NOT NULL,
            requested_changes TEXT NOT NULL,
            current_values TEXT NULL,
            reason TEXT NOT NULL,
            supporting_doc_name VARCHAR(255) NULL,
            supporting_doc_type VARCHAR(100) NULL,
            supporting_doc_size INT NULL,
            supporting_doc_data BYTEA NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'pending',
            rejection_reason TEXT NULL,
            admin_notes TEXT NULL,
            reviewed_by INT NULL,
            reviewed_at TIMESTAMP NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
        )",
        "CREATE INDEX IF NOT EXISTS idx_pur_user ON profile_update_requests(user_id)",
        "CREATE INDEX IF NOT EXISTS idx_pur_status ON profile_update_requests(status)",

        // 21. PayMongo Payment Gateway Integration
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paymongo_checkout_id VARCHAR(120) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paymongo_payment_intent_id VARCHAR(120) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paymongo_payment_id VARCHAR(120) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paymongo_source_type VARCHAR(40) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paymongo_raw_response TEXT NULL",
        "CREATE INDEX IF NOT EXISTS idx_dp_paymongo_checkout ON document_payments(paymongo_checkout_id)",
        "CREATE INDEX IF NOT EXISTS idx_dp_paymongo_pi ON document_payments(paymongo_payment_intent_id)",

        // 22. PayMongo hardening (mirror of 2026_10_12_000001_paymongo_hardening.sql)
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS verification_type VARCHAR(20) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paid_at TIMESTAMP NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS failure_reason VARCHAR(255) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS paymongo_event_id VARCHAR(120) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS checkout_url VARCHAR(500) NULL",
        "ALTER TABLE document_payments ADD COLUMN IF NOT EXISTS checkout_created_at TIMESTAMP NULL",
        "CREATE UNIQUE INDEX IF NOT EXISTS uq_dp_paymongo_payment ON document_payments(paymongo_payment_id)",
        // 'available_for_download' is 22 characters — VARCHAR(20) rejected it.
        "ALTER TABLE document_requests ALTER COLUMN status TYPE VARCHAR(40)",
        "ALTER TABLE document_fees ADD COLUMN IF NOT EXISTS description TEXT NULL",
        "ALTER TABLE document_fees ADD COLUMN IF NOT EXISTS requirements TEXT NULL",
        "INSERT INTO document_fees (document_type, amount, is_free, is_active, created_at, updated_at)
         VALUES ('other', 50.00, 0, 1, NOW(), NOW())
         ON CONFLICT (document_type) DO NOTHING",
        "DELETE FROM document_requests
          WHERE reference_no IN ('BRGY-2026-001', 'BRGY-2026-002', 'BRGY-2026-003')
            AND NOT EXISTS (SELECT 1 FROM document_payments p WHERE p.request_id = document_requests.id)",
    ];

    foreach ($statements as $sql) {
        try {
            $pdo->exec($sql);
        } catch (\PDOException $e) {
            error_log('PgSQL schema sync note: ' . $e->getMessage());
        }
    }

    // One-time: posts already live when notified_at arrived were announced (or
    // never will be), so stamp them. Otherwise the scheduled sweep would see
    // every old post as "not yet announced" and notify/SMS all of them again.
    // Future-scheduled posts stay NULL so the sweep still sends them on time.
    try {
        if (\App\Models\Setting::get('pg_notified_at_backfill_v1') !== '1') {
            $pdo->beginTransaction();
            $pdo->query('SELECT pg_advisory_xact_lock(724002)');
            $done = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'pg_notified_at_backfill_v1'")->fetchColumn();
            if ($done !== '1') {
                $pdo->exec("UPDATE announcements
                               SET notified_at = COALESCE(published_at, created_at)
                             WHERE status = 'published'
                               AND notified_at IS NULL
                               AND (published_at IS NULL OR published_at <= NOW())");
                $pdo->exec("INSERT INTO settings (setting_key, setting_value, value_type, updated_at)
                            VALUES ('pg_notified_at_backfill_v1', '1', 'string', NOW())
                            ON CONFLICT (setting_key) DO UPDATE SET setting_value = '1'");
            }
            $pdo->commit();
        }
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('PgSQL notified_at backfill note: ' . $e->getMessage());
    }

    static $datasetSeeded = false;
    if (!$datasetSeeded) {
        $datasetSeeded = true;
        try {
            if (\App\Models\Setting::get('manobo_dataset_seeded_v3') !== '1') {
                require_once __DIR__ . '/../tools/seed_manobo_pdf_dataset.php';
                seed_manobo_pdf_dataset($pdo);
                \App\Models\Setting::set('manobo_dataset_seeded_v3', '1');
            }
        } catch (\Throwable $e) {
            error_log('PgSQL seed_manobo_pdf_dataset note: ' . $e->getMessage());
        }

        try {
            if (\App\Models\Setting::get('manobo_backfilled_v4') !== '1') {
                $stats = \App\Services\TranslationService::populateMissingManoboTranslations(0);
                if ($stats['announcements'] === 0 && $stats['events'] === 0 && $stats['ordinances'] === 0) {
                    \App\Models\Setting::set('manobo_backfilled_v4', '1');
                }
            }
        } catch (\Throwable $e) {
            error_log('PgSQL populateMissingManoboTranslations note: ' . $e->getMessage());
        }

        try {
            if (\App\Models\Setting::get('demo_sample_data_v1') !== '1') {
                require_once __DIR__ . '/../tools/seed_comprehensive_demo.php';
                seed_comprehensive_demo($pdo, 'pgsql');
                \App\Models\Setting::set('demo_sample_data_v1', '1');
            }
        } catch (\Throwable $e) {
            error_log('PgSQL seed_comprehensive_demo note: ' . $e->getMessage());
        }

        // Current trilingual sample posts (2026-10). Replaces ONLY rows flagged
        // is_sample = 1 — a post a staff member wrote on the live site is never
        // touched. No network calls, no notifications, no SMS. Runs once.
        try {
            if (\App\Models\Setting::get('demo_current_content_v2') !== '1') {
                require_once __DIR__ . '/../tools/seed_current_content.php';
                bg_seed_current_content($pdo, 'pgsql', false);
                \App\Models\Setting::set('demo_current_content_v2', '1');
            }
        } catch (\Throwable $e) {
            error_log('PgSQL seed_current_content note: ' . $e->getMessage());
        }

        // Sample residents share one test mobile (2026-10-14) so SMS to
        // "registered residents" can be checked on a real phone. Only the four
        // demo @baranggabay.ph accounts — real sign-ups keep their own number.
        try {
            if (\App\Models\Setting::get('demo_sample_phones_v1') !== '1') {
                $pdo->prepare("UPDATE users SET phone = ? WHERE role = 'resident' AND email IN (?, ?, ?, ?)")
                    ->execute(['09530781211', 'michelle@baranggabay.ph', 'juan.delacruz@baranggabay.ph',
                               'maria.clara@baranggabay.ph', 'pedro.penduko@baranggabay.ph']);
                \App\Models\Setting::set('demo_sample_phones_v1', '1');
            }
        } catch (\Throwable $e) {
            error_log('PgSQL sample phones note: ' . $e->getMessage());
        }

        // Go-live cleanup (2026-10-19, owner's request): remove the seeded demo
        // accounts and THEIR document requests/payments. Matches only the fixed
        // seeder emails and test domains (App\Services\DemoCleanup) — real
        // residents, requests and payments are never matched. Sample posts the
        // demo staff authored move to the superadmin. Once; result in audit_logs.
        try {
            if (\App\Models\Setting::get('demo_accounts_removed_v1') !== '1') {
                $removed = (new \App\Services\DemoCleanup($pdo))->run();
                $summary = count($removed['accounts']) . ' demo account(s) removed: '
                    . implode(', ', array_column($removed['accounts'], 'email'))
                    . ' | ' . json_encode($removed['counts']);
                $pdo->prepare('INSERT INTO audit_logs (user_id, action, description) VALUES (NULL, ?, ?)')
                    ->execute(['system.demo_cleanup', mb_substr($summary, 0, 4000)]);
                error_log('[demo cleanup] ' . $summary);
                \App\Models\Setting::set('demo_accounts_removed_v1', '1');
            }
        } catch (\Throwable $e) {
            error_log('PgSQL demo cleanup note: ' . $e->getMessage());
        }

        // Sample posts doubled when two instances booted together and both ran
        // the sample seeder. Every boot: drop the newer copy (is_sample only).
        try {
            $dupes = (new \App\Services\DemoCleanup($pdo))->removeDuplicateSamples();
            if ($dupes) {
                error_log('[sample dedupe] ' . json_encode($dupes));
            }
        } catch (\Throwable $e) {
            error_log('PgSQL sample dedupe note: ' . $e->getMessage());
        }

        // One-time fix for times stored while the session ran in UTC: every
        // timestamp the DATABASE stamped (column default NOW/CURRENT_TIMESTAMP,
        // or a column only ever set with NOW() in SQL: verified_at, paid_at, ...)
        // moves to Philippine time. Values PHP wrote (event dates, published_at,
        // schedules) were already local and are untouched.
        // An advisory lock + the setting make it run exactly once even when
        // two instances boot together.
        try {
            if (\App\Models\Setting::get('pg_tz_shift_v1') !== '1') {
                $offset = (new \DateTimeZone(date_default_timezone_get()))->getOffset(new \DateTime('now', new \DateTimeZone('UTC')));
                $pdo->beginTransaction();
                $pdo->query('SELECT pg_advisory_xact_lock(724001)');
                $done = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'pg_tz_shift_v1'")->fetchColumn();
                if ($done !== '1' && $offset !== 0) {
                    $cols = $pdo->query(
                        "SELECT table_name, column_name FROM information_schema.columns
                          WHERE table_schema = current_schema()
                            AND data_type = 'timestamp without time zone'
                            AND (column_default ILIKE '%now()%' OR column_default ILIKE '%current_timestamp%'
                                 OR column_name IN ('last_seen_at','verified_at','revoked_at','resolved_at','released_at',
                                    'deleted_at','completed_at','used_at','reviewed_at','ready_at','paid_at','login_at',
                                    'document_uploaded_at','checked_in_at','undone_at','totp_confirmed_at','printed_at',
                                    'print_requested_at','orphaned_at','notified_at','logout_at','last_login_at','issued_at',
                                    'dispatched_at','delivered_at','claimed_at','checkout_created_at','archived_at','ai_summary_at'))"
                    )->fetchAll(PDO::FETCH_NUM);
                    foreach ($cols as [$table, $column]) {
                        if (preg_match('/^\w+$/', $table . $column)) {
                            $pdo->exec("UPDATE \"{$table}\" SET \"{$column}\" = \"{$column}\" + INTERVAL '{$offset} seconds' WHERE \"{$column}\" IS NOT NULL");
                        }
                    }
                    error_log('[tz shift] moved ' . count($cols) . ' timestamp column(s) by ' . $offset . 's');
                }
                // Marked done inside the locked transaction, so an instance
                // waiting on the lock sees it and never shifts twice.
                $pdo->exec("INSERT INTO settings (setting_key, setting_value, value_type, updated_at)
                            VALUES ('pg_tz_shift_v1', '1', 'string', NOW())
                            ON CONFLICT (setting_key) DO UPDATE SET setting_value = '1'");
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('PgSQL tz shift note: ' . $e->getMessage());
        }

        // Rebuild the voice word index once: PostScript now reads translations
        // stored as HTML as clean sentences, and the Bisaya word list grew, so
        // the hub's per-language word counts were stale.
        try {
            if (\App\Models\Setting::get('voice_usage_rebuild_v2') !== '1') {
                \App\Models\Setting::set('voice_usage_rebuild_v2', '1');   // first, so two boots never both run it
                \App\Services\VoiceUsageIndex::rebuild();
            }
        } catch (\Throwable $e) {
            error_log('PgSQL voice usage rebuild note: ' . $e->getMessage());
        }

        // Bisaya word list from Wiktionary (2026-10-19): ~6,500 Cebuano words
        // for the MN translator and voice trainer. Skips headwords already
        // present, so it never duplicates or overwrites an edited word. Once.
        try {
            if (\App\Models\Setting::get('bisaya_wiktionary_v1') !== '1') {
                require_once __DIR__ . '/../tools/import-bisaya-wiktionary.php';
                bg_import_bisaya_wiktionary($pdo);
                \App\Models\Setting::set('bisaya_wiktionary_v1', '1');
            }
        } catch (\Throwable $e) {
            error_log('PgSQL bisaya wiktionary note: ' . $e->getMessage());
        }

        // Sample post covers became real, credited Commons photos (2026-10-17):
        // the drawn .png covers were replaced by .jpg files of the same name.
        // Matches only is_sample rows still on the old bundled .png, so it is a
        // no-op after the first run and never touches a staff upload.
        try {
            foreach (['announcements', 'events'] as $table) {
                $pdo->exec("UPDATE {$table} SET cover_image_url = REPLACE(cover_image_url, '.png', '.jpg')
                            WHERE is_sample = 1 AND cover_image_url LIKE 'assets/images/posts/%.png'");
            }
        } catch (\Throwable $e) {
            error_log('PgSQL sample covers note: ' . $e->getMessage());
        }
    }
}
}

/**
 * Apply every *.sql file under database/migrations/, in filename order.
 * Failures are logged and non-fatal so one bad statement cannot block others.
 */
if (!function_exists('runPendingMigrations')) {
function runPendingMigrations(PDO $pdo, string $driver = 'mysql'): void
{
    $migrationsDir = __DIR__ . '/../database/migrations';
    if (!is_dir($migrationsDir)) {
        return;
    }

    $files = glob($migrationsDir . '/*.sql') ?: [];
    sort($files, SORT_STRING);

    foreach ($files as $file) {
        $sql = file_get_contents($file);
        if (is_string($sql)) {
            $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql);
        }
        if ($sql === false || trim($sql) === '') {
            continue;
        }

        foreach (preg_split('/;\s*\n/', $sql) as $statement) {
            $statement = preg_replace('#^\s*(?:--[^\n]*(?:\n|$)|/\*.*?\*/\s*)+#s', '', $statement);
            $statement = trim((string) $statement);
            if ($statement === '') {
                continue;
            }
            try {
                $pdo->exec($statement);
            } catch (PDOException $e) {
                error_log(sprintf('Migration warning (%s): %s', basename($file), $e->getMessage()));
            }
        }
    }
}
}

if (!function_exists('seedAdminUser')) {
function seedAdminUser(PDO $pdo, string $driver = 'mysql'): void
{
    try {
        $stmt  = $pdo->query('SELECT COUNT(*) FROM users');
        $count = (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        return;
    }

    if ($count === 0) {
        $password = password_hash('Admin@1234', PASSWORD_BCRYPT);
        if ($driver === 'pgsql') {
            $stmt = $pdo->prepare(
                'INSERT INTO users (full_name, email, password_hash, role, status, email_verified, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO users (full_name, email, password_hash, role, status, email_verified, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
        }
        $stmt->execute([
            'Super Admin',
            'admin@baranggabay.ph',
            $password,
            'superadmin',
            'verified',
            1,
        ]);
    }
}
}

if (!function_exists('initializeDatabase')) {
function initializeDatabase(string $host, string $port, string $name, string $user, string $pass, array $options = []): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port);
    $defaultOptions = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    $pdo = new PDO($dsn, $user, $pass, !empty($options) ? $options : $defaultOptions);

    $pdo->exec(sprintf('CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $name));
    $pdo->exec(sprintf('USE `%s`', $name));

    loadDatabaseSchema($pdo, 'mysql');

    return $pdo;
}
}

if (!function_exists('loadDatabaseSchema')) {
function loadDatabaseSchema(PDO $pdo, string $driver = 'mysql'): void
{
    // Choose the right schema file for the driver
    $pgsqlSchema = __DIR__ . '/../database/schema.pgsql.sql';
    $mysqlSchema = __DIR__ . '/../database/schema.sql';

    if ($driver === 'pgsql' && file_exists($pgsqlSchema)) {
        $schemaFile = $pgsqlSchema;
    } else {
        $schemaFile = $mysqlSchema;
    }

    if (!file_exists($schemaFile)) {
        throw new RuntimeException('Database schema file not found: ' . $schemaFile);
    }

    $schema = file_get_contents($schemaFile);
    if (is_string($schema)) {
        $schema = preg_replace('/^\xEF\xBB\xBF/', '', $schema);
    }
    if ($schema === false || trim($schema) === '') {
        return;
    }

    $queries = preg_split('/;\s*\n/', $schema);
    foreach ($queries as $query) {
        $query = preg_replace('#^\s*(?:--[^\n]*(?:\n|$)|/\*.*?\*/\s*)+#s', '', (string) $query);
        $query = trim((string) $query);
        if ($query === '') {
            continue;
        }
        try {
            $pdo->exec($query);
        } catch (PDOException $e) {
            error_log('Schema load statement warning: ' . $e->getMessage());
        }
    }
}
}

/**
 * Show a clear, actionable page when the database cannot be reached.
 * Does NOT throw in production - shows a branded setup-guide page instead.
 *
 * @never-returns (calls exit)
 */
if (!function_exists('renderDbConnectionError')) {
/**
 * Why the database connection failed, in words staff can act on.
 *
 * Only the kind of failure is shown — never the host, user or password.
 *
 * @return array{code: string, title: string, detail: string, fix: list<string>}
 */
function dbFailureReason(\PDOException $e): array
{
    $msg    = strtolower($e->getMessage());
    $hasUrl = trim((string) (env('DATABASE_URL') ?: env('MYSQL_URL', ''))) !== '';
    $dash   = 'Render Dashboard &rarr; <strong>baranggabay-db</strong>';

    if (!$hasUrl) {
        return [
            'code'   => 'NO_DATABASE_URL',
            'title'  => 'DATABASE_URL is not set',
            'detail' => 'The web service has no database connection string.',
            'fix'    => [
                'Render Dashboard &rarr; <strong>baranggabay</strong> &rarr; Environment &rarr; add <code>DATABASE_URL</code>.',
                'Use the <strong>Internal Database URL</strong> from ' . $dash . ' &rarr; Connect.',
                'Save; Render redeploys by itself.',
            ],
        ];
    }
    if (str_contains($msg, 'could not translate host name') || str_contains($msg, 'name or service not known')
        || str_contains($msg, 'nodename nor servname') || str_contains($msg, 'getaddrinfo')
        || str_contains($msg, 'no such host')) {
        return [
            'code'   => 'DB_HOST_NOT_FOUND',
            'title'  => 'The database no longer exists at this address',
            'detail' => 'The database host in DATABASE_URL cannot be found. A free Render PostgreSQL is deleted after it expires, or the database was recreated with a new address.',
            'fix'    => [
                'Open ' . $dash . '. If it is gone, create a new PostgreSQL database.',
                'Copy its <strong>Internal Database URL</strong> into <strong>baranggabay</strong> &rarr; Environment &rarr; <code>DATABASE_URL</code>.',
                'Save. The system builds its tables and the admin account by itself on the first visit.',
            ],
        ];
    }
    if (str_contains($msg, 'password authentication failed') || str_contains($msg, 'access denied')) {
        return [
            'code'   => 'DB_LOGIN_REJECTED',
            'title'  => 'The database rejected the login',
            'detail' => 'The user name or password in DATABASE_URL is no longer valid (for example after a password reset).',
            'fix'    => [
                'Copy the current <strong>Internal Database URL</strong> from ' . $dash . ' &rarr; Connect.',
                'Paste it into <strong>baranggabay</strong> &rarr; Environment &rarr; <code>DATABASE_URL</code> and save.',
            ],
        ];
    }
    if (preg_match('/database "[^"]*" does not exist|unknown database/', $msg)) {
        return [
            'code'   => 'DB_NAME_WRONG',
            'title'  => 'The database name is wrong',
            'detail' => 'The server answered, but the database named in DATABASE_URL is not on it.',
            'fix'    => ['Copy the full <strong>Internal Database URL</strong> again from ' . $dash . ' &rarr; Connect into <code>DATABASE_URL</code>.'],
        ];
    }
    if (str_contains($msg, 'too many connections') || str_contains($msg, 'remaining connection slots')) {
        return [
            'code'   => 'DB_TOO_MANY_CONNECTIONS',
            'title'  => 'The database is full of connections',
            'detail' => 'Every connection slot is in use. This usually clears by itself.',
            'fix'    => ['Wait a minute and reload. If it stays, restart the <strong>baranggabay</strong> service in Render.'],
        ];
    }

    // Refused, timed out, or closed: the database exists but is not accepting
    // connections — on Render's free plan, an expired (suspended) database.
    return [
        'code'   => 'DB_UNREACHABLE',
        'title'  => 'The database is not accepting connections',
        'detail' => 'Render free PostgreSQL databases expire 30 days after they are created and stop accepting connections (the data is kept about 14 more days, then deleted). It may also be suspended or restarting.',
        'fix'    => [
            'Open ' . $dash . ' and read its status.',
            'If it says <strong>expired</strong> or <strong>suspended</strong>: upgrade it to a paid instance to keep all data, or create a new free database and put its <strong>Internal Database URL</strong> in <code>DATABASE_URL</code> (starts empty; the system rebuilds its tables).',
            'If it is <strong>available</strong>, wait a minute and reload; then check <code>DATABASE_URL</code> matches its Internal Database URL.',
        ],
    ];
}

function renderDbConnectionError(string $host, \PDOException $e): never
{
    $debug  = (($_ENV['APP_DEBUG'] ?? 'false') === 'true');
    $reason = dbFailureReason($e);

    error_log('[DB] Connection failed [' . $reason['code'] . '] (host=' . $host . '): ' . $e->getMessage());

    if ($debug || php_sapi_name() === 'cli') {
        throw $e;
    }

    http_response_code(503);
    header('Retry-After: 60');
    header('Cache-Control: no-store');

    // /health answers in JSON, so the reason can be checked from outside.
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (preg_match('#/health/?$#', $path)) {
        // 200, not 503: the web app itself is up. Render only puts a deploy
        // live after /health passes, so a 503 here would keep the previous
        // build serving even when this one carries the fix or the guidance.
        http_response_code(200);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'app'      => 'ok',
            'database' => 'down',
            'reason'   => $reason['code'],
            'title'    => $reason['title'],
            'commit'   => substr((string) (getenv('RENDER_GIT_COMMIT') ?: ''), 0, 7),
        ], JSON_PRETTY_PRINT);
        exit(1);
    }

    header('Content-Type: text/html; charset=UTF-8');
    $title  = htmlspecialchars($reason['title'], ENT_QUOTES, 'UTF-8');
    $detail = htmlspecialchars($reason['detail'], ENT_QUOTES, 'UTF-8');
    $code   = htmlspecialchars($reason['code'], ENT_QUOTES, 'UTF-8');
    $steps  = implode('', array_map(static fn (string $s): string => '<li>' . $s . '</li>', $reason['fix']));

    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>BarangGabay — Database Unavailable</title>
  <style>
    *{box-sizing:border-box;margin:0;padding:0}
    body{min-height:100vh;background:linear-gradient(180deg,#ecf3ea,#d8e9db);
         display:flex;align-items:center;justify-content:center;
         font-family:'Segoe UI',system-ui,sans-serif;padding:1rem}
    .card{background:#fff;border-radius:1.25rem;padding:2.5rem 2rem;max-width:560px;width:100%;
          box-shadow:0 24px 80px rgba(15,64,35,.12);text-align:center;border:1px solid #e4ece6}
    .icon{font-size:2.6rem;margin-bottom:1rem}
    h1{color:#1a6b3a;font-size:1.3rem;font-weight:800;margin-bottom:.6rem}
    p{color:#4a5568;line-height:1.7;font-size:.9rem;margin-bottom:.5rem}
    .reason{display:inline-block;background:#fff4e5;color:#8a4b00;border:1px solid #f5d0a0;border-radius:999px;
            padding:.2rem .8rem;font-size:.75rem;font-weight:700;font-family:monospace;margin-bottom:.9rem}
    .steps{text-align:left;background:#f4f9f5;border-radius:.75rem;padding:1.1rem 1.4rem;margin:1.1rem 0}
    .steps li{color:#374151;font-size:.85rem;line-height:1.75;margin-left:1.1rem;margin-bottom:.35rem}
    code{background:#e8f5e9;padding:.1rem .35rem;border-radius:.25rem;font-size:.8rem;color:#1a6b3a;font-family:monospace}
    .btn{display:inline-block;margin-top:1rem;background:#1a6b3a;color:#fff;text-decoration:none;
         padding:.7rem 1.8rem;border-radius:.625rem;font-weight:700;font-size:.875rem}
    .btn:hover{background:#145730}
  </style>
</head>
<body>
  <div class="card">
    <div class="icon">&#128451;</div>
    <h1>{$title}</h1>
    <span class="reason">{$code}</span>
    <p>{$detail}</p>
    <div class="steps">
      <p style="font-weight:700;margin-bottom:.5rem;color:#1a6b3a;">How to fix it</p>
      <ol>{$steps}</ol>
    </div>
    <p style="font-size:.8rem;color:#94a3b8;">Hindi makakonekta ang sistema sa database. Sundin ang mga hakbang sa itaas sa Render dashboard.</p>
    <a href="https://dashboard.render.com" class="btn">Open Render Dashboard</a>
  </div>
</body>
</html>
HTML;
    exit(1);
}
}

