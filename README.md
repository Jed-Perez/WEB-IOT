# GreenPulse

GreenPulse is a greenhouse monitoring and control application built on CodeIgniter 4. It includes account authentication, greenhouse dashboards, sensor telemetry, alerts, actuator commands, reports, and account/security administration.

## Requirements

- PHP 8.2 or newer with `intl`, `mbstring`, `mysqli`, and `json`
- Composer
- MySQL or MariaDB

## Setup

1. Install PHP dependencies:

   ```powershell
   composer install
   ```

2. Copy `env` to `.env`. Set `app.baseURL` to the URL used to access the application. For the built-in server, use `http://localhost:8080/`. If using XAMPP from this folder, use `http://localhost/WEB_IOT/public/` and configure Apache to allow the `public` directory's `.htaccess` rewrites.

3. Configure `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `.env`. For a new installation, create an empty `utf8mb4` database first. The migration creates the schema and is not an upgrade migration: do not run it against a database that already contains GreenPulse tables.

4. Create the schema and initial greenhouse/device configuration:

   ```powershell
   php spark migrate
   php spark db:seed GreenPulseSeeder
   ```

5. Start the development server:

   ```powershell
   php spark serve
   ```

   Open the configured base URL. Register an account at `/register`; the seeder intentionally does not create a default user.

## Configuration

- Database connection settings can be supplied as `DB_*` values or the standard `database.default.*` CodeIgniter settings.
- SMTP settings are optional. Configure `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_USERNAME`, `SMTP_PASSWORD`, and `SMTP_FROM_EMAIL` before using email-based password recovery. Keep credentials only in the untracked `.env`.
- Notification settings include `NOTIFICATIONS_ENABLED`, `ALERT_EMAILS`, the alert delay/repeat limits, and `ALERT_HOURLY_LIMIT`. If `ALERT_EMAILS` is empty, notifications go to active administrators.
- Backups are stored under `writable/backups`; `BACKUP_KEEP` controls retention. Use HTTPS and a strong `encryption.key` before deploying outside local development.

## Routes

- Browser pages: `/`, `/login`, `/register`, `/forgot-password`, `/reset-password`, and `/dashboard`
- Greenhouse APIs: `/api/dashboard`, `/api/history`, `/api/history/export`, and `/api/reports`
- Device APIs: `/api/device/telemetry`, `/api/device/commands`, `/api/device/commands/ack`, and `/api/device/state`
- Administration APIs: `/api/users`, `/api/activity`, and `/api/operations`

Device endpoints require the device credentials configured through the application; user-facing endpoints use the existing session and CSRF checks. API failures return JSON with an `error` field.

### ESP32 partial readings

`POST /api/device/telemetry` accepts numeric `temperature`, `humidity`, `ph`, `tds`, `water_temperature` (0-50 C), `ph_voltage` (0-5.2 V), and `tds_voltage` (0-3.3 V). Omit unavailable measurements or send JSON `null`; at least one valid measurement is required, including voltage-only packets. Zero is a real measurement. Voltages are stored and exported but never treated as calibrated pH/ppm.

Optional `diagnostics` reports `ph` and `tds` calibration state, for example `{"ph":{"calibrated":true,"calibrated_at":"2026-12-01"}}`. Dates are optional. A calibrated measurement accompanied by `calibrated:false` is rejected. Older firmware without diagnostics remains supported and displays calibration as not reported.

For an existing database (including installations without migration tracking), start MySQL and run:

```powershell
php spark greenpulse:telemetry-upgrade
php spark greenpulse:sensor-upgrade
```

These upgrades preserve existing readings, add water temperature and diagnostic storage, and add persistent alert tracking. Fresh installations receive the changes through `php spark migrate`. Water temperature starts with an editable 18-24 C target; review that target for your crop in Settings.

### Sensor reliability and history

- Cards show the sample age and distinguish server disconnection, device disconnection, stale samples, unavailable sensors, disabled calibration, and unavailable conversion. Stale values remain visible as last stored samples, without an in-range badge. The default stale limit is 120 seconds.
- Alerts open only after a continuous abnormal period and resolve only after continuous normal readings. Both default to 60 seconds. Missing samples, stale gaps, changed thresholds, and switching between too high and too low restart the candidate period. Missing samples never resolve an existing alert.
- Set `SENSOR_STALE_SECONDS`, `SENSOR_ALERT_SECONDS`, and `SENSOR_RECOVERY_SECONDS` in `.env` to configure these periods. Alert/recovery allow 0-3600 seconds; freshness allows 30-600 seconds. Existing email delivery delay settings are separate.
- History uses 5-minute averages for ranges up to 24 hours, hourly averages up to 8 days, and daily UTC averages for longer ranges. Every sample in the requested range contributes; empty intervals stay empty. Hover over points for min/max and sample counts. The table shows the latest 100 raw rows; CSV exports every raw row in the selected range. Maximum range remains 31 days.
- Water temperature appears in the dashboard, history, CSV export, and daily reports. It also remains the temperature input for the existing TDS compensation formula.

### Calibration and firmware v3

The sketch at `firmware/GreenPulse/GreenPulse.ino` uploads available measurements while calibration is incomplete. Wi-Fi credentials and the device key stay in the ignored `firmware/GreenPulse/secrets.h`; new checkouts can copy `secrets.example.h`. The sketch requires the libraries in its includes and ArduinoJson 7.

Probe conversion values and optional dates are in `firmware/GreenPulse/Calibration.h`. Both flags remain disabled until verified values are supplied. Adjusting a probe does not recover missing conversion coefficients. Administrators can use **Settings > Probe calibration calculator** with two pH buffer/voltage pairs or a TDS reference solution, measured voltage, and water temperature. The calculator uses the current firmware equation; confirm it matches your probe model. It does not change the device. Copy calculated values into the header, verify against reference solutions, enable the corresponding flag, then build and upload. Dates must be YYYY-MM-DD or empty when unknown.

With firmware v3, automatic cooling continues through Wi-Fi/server loss using the last valid thresholds received since startup. A restart requires a valid threshold response before cooling starts. Air temperature must remain valid and less than 15 seconds old. Disconnection cancels manual mode and returns to local automatic control. Manual ON remains time-limited, cooldown and hysteresis remain active, and an invalid/stale temperature stops the relay. Compile-time scenario checks in `FanPolicyChecks.h` exercise the same policy used by the safety task.

### Device transport

`firmware/GreenPulse/Transport.h` contains the endpoint and trusted root CA. The existing local HTTP endpoint remains configured for development. For HTTPS deployment, set `API_BASE` to your HTTPS hostname, paste its trusted CA certificate into `API_ROOT_CA` (a C++ raw string works for PEM), and set `ALLOW_LOCAL_HTTP = false`. HTTPS never disables certificate verification and refuses to start without a CA and synchronized clock. Ensure your ESP32 can reach an NTP server and that the certificate matches the hostname. No hosting certificate or HTTPS endpoint is provisioned by these code changes.

For local Spark, replace the IP in `Transport.h` with the server LAN IP and run `php spark serve --host 0.0.0.0 --port 8080`. Upload the newly compiled firmware to activate water-temperature telemetry, diagnostics, and offline cooling; web changes alone do not update the board.

### ESP32 from VS Code

Open this project folder in VS Code and edit `firmware/GreenPulse/GreenPulse.ino`. The tasks use the Arduino CLI bundled with the existing Windows Arduino IDE installation, plus its installed ESP32 core and sensor libraries; the Arduino IDE window does not need to be open.

- **Ctrl+Shift+B** runs **ESP32: Build**.
- **Terminal → Run Task → ESP32: Upload (COM8)** builds the current sketch and uploads it only if compilation succeeds.
- **Terminal → Run Task → ESP32: Serial Monitor (COM8)** opens the serial connection at 115200 baud. Stop the monitor with **Ctrl+C** before uploading again, and close any Arduino IDE Serial Monitor holding COM8.

The task definitions are in `.vscode/tasks.json`; change both COM8 entries if Windows assigns another port. They use `%LOCALAPPDATA%/Programs/Arduino IDE/resources/app/lib/backend/resources/arduino-cli.exe` and `%USERPROFILE%/.arduinoIDE/arduino-cli.yaml`. Adjust these paths if Arduino is installed elsewhere. Build output stays under `build/arduino-compile`.

## Scheduled maintenance

Run these commands from the project directory using the same `.env` configuration as the web application:

```powershell
php spark greenpulse:notifications
php spark greenpulse:backup
php spark greenpulse:restore-verify writable/backups/greenpulse-backup.jsonl.gz
php spark greenpulse:restore writable/backups/greenpulse-backup.jsonl.gz greenpulse_recovered_review
```

Schedule notifications at an interval appropriate for the configured alert delays and schedule backups according to the site's recovery requirements. Restore commands accept trusted local backups only; restore creates a new database and never overwrites the active application database.

## Validation

```powershell
php spark routes
composer test -- --no-coverage
node --test tests/*.test.cjs
```

With MySQL running and both sensor upgrades applied, run `php tests/integration/partial-telemetry.php` and `php tests/integration/sensor-reliability.php` to check storage, snapshots, history, alerts, and reports using temporary tables only.

The starter database tests require PHP's `sqlite3` extension; it is not required for the MySQL-backed application at runtime.
