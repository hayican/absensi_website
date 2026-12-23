<p align="center">
  <a href="./README.md">ðŸ‡®ðŸ‡© Bahasa Indonesia</a> Â· <strong>ðŸ‡¬ðŸ‡§ English</strong>
</p>

# Absensi Web â€” PT. Nusantara Demo

A web-based employee attendance and workforce management system (**public portfolio**) featuring anti-fraud GPS & live-camera verification, field sales visits, leave & compensatory day-off (`Ganti Hari`) workflows, HR daily recaps, multi-sheet Excel exports, and an append-only audit log backed by an HMAC hash chain.

> **Portfolio Notice:** All company identities (**PT. Nusantara Demo**), branch names, addresses, map coordinates, logos, and demo accounts in this repository are **fictional/dummy data** for demonstration purposes only.

---

## Architecture & Tech Stack

| Layer | Technology |
| --- | --- |
| **Backend** | PHP 8.5, Laravel 13, Laravel Fortify |
| **Frontend Bridge** | Inertia.js v3 + Laravel Wayfinder (type-safe routes) |
| **UI & Styling** | Svelte 5 (Runes), Tailwind CSS v4, `bits-ui`, Lucide Icons |
| **Maps & Geolocation** | Leaflet + OpenStreetMap (Nominatim Geocoding & Google Maps Shortlink Parser) |
| **Excel Import/Export** | `maatwebsite/excel` v4 (Excel/CSV sanitizer against formula injection) |
| **Media & Evidence** | `intervention/image` v4 (compression, EXIF stripping, private signed URLs) |
| **Database & Infra** | MySQL 8.4 (or SQLite for fast testing), Redis 7, Nginx, Docker Compose |
| **Testing & Quality** | Pest v5, PHPStan/Larastan, Laravel Pint, ESLint, `svelte-check`, GitHub Actions |

---

## Key Features

### 1. Authentication, Security & Privacy Compliance
- Sign in with **Employee ID (NIK)** or **Email** (public registration and self-service password reset are disabled for internal HR control).
- **Rate-limiting & account lockout** per NIK + IP pair with manual unlock by HR Admin.
- **Single active session** enforcement (prevents simultaneous account sharing across devices).
- Forced password change on first login (`must_change_password`) with localized complexity validation.
- **Privacy consent screen** (aligned with Indonesia's UU PDP) covering GPS, camera, and supporting document access.
- **`httpOnly` device cookie** (`absensi_device_id`), strict security headers (CSP, HSTS, `X-Frame-Options: DENY`), and encrypted PII columns with blind indexes.
- Single-use tokens (`TokenGuardService`) for GPS & live camera capture sessions.

### 2. Office Attendance & Anti-Fraud
- Clock-in & clock-out with **geofence radius verification** (Haversine distance check against active office coordinates).
- **Live camera selfie** (gallery uploads blocked) with client-side compression and private storage in `storage/app/private`.
- Anomaly/spoofing detection (`AntiFraudService`) & automatic flagging for HR review.
- Manual attendance correction/request submission with supporting attachments and HR approval flow.
- Attendance history & calendar view displaying workdays, national/local holidays, and approved leaves.

### 3. Field Sales Visits
- Registered outlet search and **NOO (New Open Outlet)** submissions pending HR verification.
- **Visit In / Visit Out** workflow with multi-category activities (Stock Check, Order, Display Merchandising, Store Closed, etc.).
- **Free-place visits** with the ability for HR to promote visited places into registered outlets.
- Suspicious visit watchlist (short duration/unusual location) with review & dismiss controls.

### 4. Leave Management & Compensatory Day-Off (`Ganti Hari`)
- Multi-day leave/permission requests with automatic balance calculation (`base_quota`, prorated deductions, collective leave, used, pending, adjustments).
- **Partial cancellation** support with automatic leave balance restoration.
- **Ganti Hari** (compensatory day-off) requests and shift schedule overrides by HR Admin.

### 5. HR Dashboard, Master Data & Exports
- HR overview dashboard, approval queue, global search, and detailed **daily recap** per employee and visit.
- **Full Master Data**: Divisions, Offices & Outlets (with **Leaflet Map Picker** + Excel import), Shifts & Shift Patterns, Holidays (national & branch-local), Activity Categories, and Employee Profiles (wizard + Excel import).
- Configurable **Export Mapping** and multi-sheet Excel/CSV report downloads.

### 6. Audit Logs & Automation
- **Append-only audit log** secured with an **HMAC hash chain** (plus MySQL triggers preventing `UPDATE`/`DELETE`).
- In-app notifications and attendance rejection emails.
- Scheduled commands: auto-close missed attendance, shift schedule generation, annual leave maintenance, orphan file pruning, and retention cleanup.

---

## Repository Structure

```text
app/
â”œâ”€â”€ Console/Commands/        # Scheduled jobs (shifts, auto-close, retention, maintenance)
â”œâ”€â”€ Enums/                   # Domain enums (roles, attendance, leave, locations, audit)
â”œâ”€â”€ Exports/                 # Multi-sheet & tabular Excel report generators
â”œâ”€â”€ Http/
â”‚   â”œâ”€â”€ Controllers/
â”‚   â”‚   â”œâ”€â”€ Admin/           # HR dashboard, reviews, recaps, exports, master data
â”‚   â”‚   â”œâ”€â”€ Attendance/      # Office attendance, sales visits, history, requests
â”‚   â”‚   â”œâ”€â”€ Auth/            # Privacy consent flow
â”‚   â”‚   â”œâ”€â”€ Leave/           # Leave & compensatory day-off (Ganti Hari)
â”‚   â”‚   â”œâ”€â”€ Security/        # GPS/camera tokens & signed evidence URLs
â”‚   â”‚   â””â”€â”€ Settings/        # Profile & account security
â”‚   â””â”€â”€ Middleware/          # Active user, single session, consent, role, CSP headers
â”œâ”€â”€ Mail/ & Notifications/   # Status notifications & rejection emails
â”œâ”€â”€ Models/                  # Eloquent models
â””â”€â”€ Services/                # GeoLocation, AntiFraud, AuditLogger, TokenGuard, etc.
resources/js/
â”œâ”€â”€ components/              # UI components (bits-ui/Tailwind), camera, Leaflet maps
â”œâ”€â”€ layouts/                 # Auth, HR App Sidebar, and Mobile Employee layouts
â”œâ”€â”€ lib/                     # GPS client, image compressor, permissions, theme state
â””â”€â”€ pages/                   # Inertia Svelte 5 pages (admin, office, auth, settings)
database/                    # 39 migrations, factories, and demo seeder
tests/                       # 42 automated test files (Pest v5)
```

---

## Running Locally

### Option A â€” Direct PHP & Node (SQLite, Quick Start)

**Prerequisites:** PHP `>= 8.3` (`gd`, `mbstring`, `pdo_sqlite`/`pdo_mysql`, `zip`), Composer 2, Node.js `>= 22`.

```bash
# 1. Clone the repository
git clone https://github.com/hayican/absensi_website.git
cd absensi_website

# 2. Install backend & frontend dependencies
composer install
npm install

# 3. Prepare environment
cp .env.example .env
php artisan key:generate

# 4. For quick SQLite development, update .env:
#    DB_CONNECTION=sqlite
#    CACHE_STORE=database
#    SESSION_DRIVER=database
#    QUEUE_CONNECTION=sync
#    SESSION_SECURE_COOKIE=false
touch database/database.sqlite

# 5. Run migrations & demo seeder
php artisan migrate --seed

# 6. Build frontend assets (or run `npm run dev` for HMR)
npm run build

# 7. Start local server
php artisan serve
```

Open `http://localhost:8000` in your browser.

### Option B â€” Docker Compose (MySQL 8.4 + Redis 7 + Nginx)

```bash
cp .env.example .env
docker compose up -d --build
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
npm install && npm run build
```

Open `http://localhost:8080` in your browser.

> For local development with Mailpit, `docker-compose.override.yml` is loaded automatically when running `docker compose up -d`.

---

## Demo Accounts (Seeder)

All seeded accounts use the default password **`password`** *(must be changed before any non-local deployment)*:

| Role | Employee ID | Email | Branch |
| --- | --- | --- | --- |
| **HR Admin** | `HR001` | `hr1@example.com` | Head Office (`JKT`, 5 workdays) |
| **HR Admin** | `HR002` | `hr2@example.com` | West Branch (`BRW`, 6 workdays) |
| **Employee** | `OFF001` | `office@example.com` | Head Office (`JKT`) |
| **Sales / Employee** | `SLS001` | `sales@example.com` | West Branch (`BRW`) |

---

## Testing & Quality Checks

```bash
# Run Pest test suite (SQLite in-memory)
./vendor/bin/pest

# Run Pest test suite on MySQL (includes audit log trigger verification)
./vendor/bin/pest -c phpunit.mysql.xml

# Code formatting (PHP)
./vendor/bin/pint --test

# Static analysis (PHPStan/Larastan)
./vendor/bin/phpstan analyse

# Frontend type check & lint
npm run types:check
npm run check
```

---

## Security Notes

- Never commit `.env`, `APP_KEY`, `AUDIT_HMAC_KEY`, or uploaded files under `storage/app/private`.
- Set `SESSION_SECURE_COOKIE=true` and `APP_DEBUG=false` in production.
- Configure `TRUSTED_PROXIES` with specific reverse-proxy IPs/CIDRs (do not use `*`).

---

## License

Released under the **MIT** License. See [LICENSE](./LICENSE) for details.
