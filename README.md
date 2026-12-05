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
- Configure `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_USERNAME`, `SMTP_PASSWORD`, and `SMTP_FROM_EMAIL` before using registration or email-based password recovery. Keep credentials only in the untracked `.env`. For Gmail, use `smtp.gmail.com`, port `587`, `tls`, your sender Gmail address for username/from, and a [Google app password](https://support.google.com/mail/answer/185833) (requires 2-Step Verification; not your normal account password).
- Registration sends a six-digit email code before creating the user. Codes expire after 10 minutes, allow five attempts, and can be used once. Resending replaces the previous code; sending and verification also have per-address and per-IP limits. Complete registration in the same browser within an hour. Delivery failure never creates an account. Existing accounts are unaffected; verified staff still require administrator approval. Email verification supports Gmail and other valid recipient addresses.
- Notification settings include `NOTIFICATIONS_ENABLED`, `ALERT_EMAILS`, the alert delay/repeat limits, and `ALERT_HOURLY_LIMIT`. If `ALERT_EMAILS` is empty, notifications go to active administrators.
- Backups are stored under `writable/backups`; `BACKUP_KEEP` controls retention. Use HTTPS and a strong `encryption.key` before deploying outside local development.

## Routes

- Browser pages: `/`, `/login`, `/register`, `/forgot-password`, `/reset-password`, and `/dashboard`
- Greenhouse APIs: `/api/dashboard`, `/api/history`, `/api/history/export`, and `/api/reports`
- Device APIs: `/api/device/telemetry`, `/api/device/commands`, `/api/device/commands/ack`, and `/api/device/state`
- Administration APIs: `/api/users`, `/api/activity`, and `/api/operations`

Device endpoints require the device credentials configured through the application; user-facing endpoints use the existing session and CSRF checks. API failures return JSON with an `error` field.

### ESP32 partial readings

`POST /api/device/telemetry` accepts numeric `temperature`, `humidity`, `ph`, `water_temperature` (0-50 C), and `ph_voltage` (0-5.2 V). Omit unavailable measurements or send JSON `null`; at least one valid measurement is required, including voltage-only packets. Zero is a real measurement. The TDS probe is not part of active monitoring and is never required; legacy TDS fields remain optional for compatibility and historical records.

Optional `diagnostics.ph` reports pH calibration state, for example `{"ph":{"calibrated":true,"calibrated_at":"2026-12-01"}}`. Dates are optional. A calibrated measurement accompanied by `calibrated:false` is rejected. Older firmware without diagnostics remains supported and displays calibration as not reported.

The device's numeric `ph` is the final measurement: neither the API nor the dashboard applies slope, offset, or voltage-divider correction to it. pH 0 and 14 are accepted; omitted or null pH remains unavailable while other readings are saved. `ph_voltage` is the original voltage after the device's divider correction, not a pH value. Optional `diagnostics.ph.slope`, `offset`, and `voltage_divider` are stored and displayed as metadata only. Calibration remains enabled when firmware reports `calibrated:true`, even if that sample has no valid pH. No calibration date or calculator step is required to display readings.

For an existing database (including installations without migration tracking), start MySQL and run:

```powershell
php spark greenpulse:telemetry-upgrade
php spark greenpulse:sensor-upgrade
```

These upgrades preserve existing readings, add water temperature and diagnostic storage, and add persistent alert tracking. Fresh installations receive the changes through `php spark migrate`. Water temperature starts with an editable 18-24 C target; review that target for your crop in Settings.

### Sensor reliability and history

- Dashboard readings refresh every 5 seconds. Cards show the last received timestamp in Asia/Manila and the age of each sensor sample; stale values remain visible without an in-range badge. The default stale limit is 60 seconds for the 15-second ESP32 upload interval.
- MySQL stamps telemetry and supplies the dashboard clock in UTC; browser timestamps are parsed as UTC and rendered explicitly in Asia/Manila. The ESP32 does not assign telemetry timestamps.
- Alerts open only after a continuous abnormal period and resolve only after continuous normal readings. Both default to 60 seconds. Missing samples, stale gaps, changed thresholds, and switching between too high and too low restart the candidate period. Missing samples never resolve an existing alert.
- Set `SENSOR_STALE_SECONDS`, `SENSOR_ALERT_SECONDS`, and `SENSOR_RECOVERY_SECONDS` in `.env` to configure these periods. Alert/recovery allow 0-3600 seconds; freshness allows 30-600 seconds. Existing email delivery delay settings are separate.
- History uses 5-minute averages for ranges up to 24 hours, hourly averages up to 8 days, and daily UTC averages for longer ranges. Every sample in the requested range contributes; empty intervals stay empty. Hover over points for min/max and sample counts. The table shows the latest 100 raw rows; CSV exports every raw row in the selected range. Maximum range remains 31 days.
- Water temperature appears in the dashboard, history, CSV export, charts, and daily reports.
- TDS is permanently excluded from live cards, charts, threshold settings, calibration, alerts, notifications, and daily reports. TDS data and incidents already in the database are preserved; raw history exports retain their legacy TDS columns. No TDS values are synthesized or substituted.

### Calibration and firmware without TDS

The sketch at `firmware/GreenPulse/GreenPulse.ino` uploads available measurements while calibration is incomplete. Wi-Fi credentials and the device key stay in the ignored `firmware/GreenPulse/secrets.h`; new checkouts can copy `secrets.example.h`. The sketch requires the libraries in its includes and ArduinoJson 7.

The current sketch uses DHT22 air temperature/humidity, DS18B20 water temperature, and pH on ADS1115 channel A0. It never reads or sends TDS. Available readings upload independently, including pH voltage and calibration diagnostics; invalid readings are omitted. Water temperature is restricted to the API's 0-50 C range.

pH conversion values, divider correction, and the optional date are in `firmware/GreenPulse/Calibration.h`. The supplied calibration is enabled with slope `-5.909091`, offset `21.966591`, and voltage-divider correction `2.0`. Its verified reference points are pH 4.00 at 3.0405 V and pH 6.86 at 2.5565 V (original, corrected voltages). The calibration date is unknown. The firmware reports its actual constants with telemetry. Administrators can use **Settings > Probe calibration calculator (optional)** when deliberately replacing calibration values; an already calibrated probe does not need that step. Dates must be YYYY-MM-DD or empty when unknown. The calculator does not change the device.

The current ESP32 endpoint points to `http://10.98.218.204/WEB_IOT/public/api`, the updated project. The separate older `SEMPROJ-WEBDEV-IOT` copy required every sensor and rejected missing pH/TDS; do not point this firmware back to that copy. Use the PC's current LAN address if its IP changes.

The supplied firmware stops the fan and returns to automatic mode when Wi-Fi or API contact is lost for 15 seconds. With connectivity restored, automatic control uses the dashboard temperature thresholds (18/24 C until received), with hysteresis and cooldown. Automatic control requires valid air temperature less than 15 seconds old. Manual ON is limited to 120 seconds, and command IDs persist in ESP32 Preferences to prevent replay after restart. The older `FanPolicy.h` and `FanPolicyChecks.h` describe the previous firmware's offline policy and are not used by this sketch.

### Device transport

`firmware/GreenPulse/Transport.h` contains the endpoint and trusted root CA. The existing local HTTP endpoint remains configured for development. For HTTPS deployment, set `API_BASE` to your HTTPS hostname, paste its trusted CA certificate into `API_ROOT_CA` (a C++ raw string works for PEM), and set `ALLOW_LOCAL_HTTP = false`. HTTPS never disables certificate verification and refuses to start without a CA and synchronized clock. Ensure your ESP32 can reach an NTP server and that the certificate matches the hostname. No hosting certificate or HTTPS endpoint is provisioned by these code changes.

For local Spark, replace the IP in `Transport.h` with the server LAN IP and run `php spark serve --host 0.0.0.0 --port 8080`. Upload the newly compiled firmware to activate water-temperature telemetry, diagnostics, and offline cooling; web changes alone do not update the board.

### ESP32 from VS Code

Open this project folder in VS Code and edit `firmware/GreenPulse/GreenPulse.ino`. The tasks use the Arduino CLI bundled with the existing Windows Arduino IDE installation, plus its installed ESP32 core and sensor libraries; the Arduino IDE window does not need to be open.

- **Ctrl+Shift+B** runs **ESP32: Build**.
- **Terminal → Run Task → ESP32: Upload (COM9)** builds the current sketch and uploads it only if compilation succeeds.
- **Terminal → Run Task → ESP32: Serial Monitor (COM9)** opens the serial connection at 115200 baud. Stop the monitor with **Ctrl+C** before uploading again, and close any Arduino IDE Serial Monitor holding COM9.

The task definitions are in `.vscode/tasks.json`; change both COM9 entries if Windows assigns another port. They use `%LOCALAPPDATA%/Programs/Arduino IDE/resources/app/lib/backend/resources/arduino-cli.exe` and `%USERPROFILE%/.arduinoIDE/arduino-cli.yaml`. Adjust these paths if Arduino is installed elsewhere. Build output stays under `build/arduino-compile`.

## Scheduled maintenance

### Hostinger Business alert emails

The local Windows task is separate from the deployed website. For Hostinger, upload `scripts/notifications.php` with the application, then create a **PHP** cron job in **Websites → Manage site → Cron Jobs** pointing to that file's absolute server path (not its web URL). Set every schedule field to `*` to check once per minute. Use the real path shown by the hosting account; the PHP script must remain outside the public web directory with the private application files. It refuses HTTP requests.

Set `app.baseURL` to the deployed HTTPS website URL, configure production database and SMTP credentials in the server `.env`, and set `NOTIFICATIONS_ENABLED=true` and `ALERT_DELAY_SECONDS=0`. Ensure administrator accounts are **Active** and have the correct email addresses. The configured base URL is used for the dashboard link in emails. Keep the local Windows notification task disabled when using the hosted job.

The job emails unresolved warning/critical sensor alerts, persistent device disconnections and unconfirmed equipment commands. Each message includes the issue, an action to take and a dashboard link. Normal readings and informational events do not send email. Confirmed recovery or resolution stops the incident's reminders. Check the cron output and **Email & backups → Recent email deliveries** after enabling the hosted job. Uploading the files alone does not create the cron job; local verification does not establish hosted delivery.

Administrators can use **Email & backups** to check SMTP authentication without sending mail, send a test email to their own account, process eligible alert emails, or create and restore-verify a database backup. The page shows current configuration readiness, recipient count, saved backup files and each job's last result. Browser actions require administrator access and CSRF validation, are rate-limited, and process at most three queued alert emails per run. CLI notification runs process up to 25. Test emails appear in the maintenance results; the delivery table contains greenhouse alert emails.

Page actions run once. For this Windows/XAMPP installation, run `powershell -NoProfile -File scripts/install-notification-task.ps1` to install and start **GreenPulse-WEB_IOT-Notifications**. It runs hidden every minute and at sign-in, without overlapping runs. Keep this Windows account signed in, the PC awake, MySQL running and the internet connected. The task resumes after sign-in; this is not a Windows service that runs while signed out. The script refuses to overwrite a differently configured task with the same name. Automatic backups require a separate schedule using the command below.

Alert emails always include active administrators. `ALERT_EMAILS` adds optional extra recipients; duplicate email addresses are removed. A sensor alert is eligible as soon as the application creates it (`ALERT_DELAY_SECONDS=0` by default), after the existing sensor persistence check. The minute-by-minute worker also catches older unresolved alerts after downtime; emails include the last alert update time. Existing repeat, retry and hourly limits prevent an email on every sensor upload. SMTP credentials stay in the server `.env`; they are never returned by the operations API. Backups remain in the private `writable/backups` directory.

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
