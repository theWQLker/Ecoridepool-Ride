# EcoRidePool — Carpooling Platform

A mobile-first carpooling web application built with Slim PHP, MySQL, and MongoDB. Drivers can create and manage trips; passengers can search, filter, and book in real time.

---

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.2, Slim Framework 4, PHP-DI |
| Relational DB | TiDB Cloud Serverless (MySQL-compatible, TLS) — trips, users, bookings, reviews |
| Document DB | MongoDB Atlas — user preferences |
| Frontend | Twig templates, vanilla JS |
| Runtime | Docker image `php:8.2-apache` (`pdo_mysql`, `mongodb` extensions) |
| Hosting | Render, free web service — see [docs/deploiement.md](docs/deploiement.md) |
| Health check | `GET /health` — 200 when MySQL and MongoDB respond, 503 otherwise |

---

## Features

- **Authentication** — registration, login, session management
- **Trip management** — drivers create trips, start them and mark them completed
- **Booking system** — passengers search, filter, and join trips
- **Role-based dashboards** — separate views for Admin, Driver, and Passenger
- **Advanced search** — filter by price, duration, eco-friendliness
- **Preference management** — MongoDB-backed user preferences
- **Reviews and moderation** — passengers review drivers, employees approve or reject reviews (MySQL)

---

## Architecture

```
Ecoridepool-Ride/
├── app/
│   ├── Controllers/    # One controller per area (users, trips, bookings, reviews, admin, employee)
│   ├── Models/         # Data access helpers
│   ├── Services/       # Database (MySQL, lazy) and PrefsService (MongoDB)
│   ├── templates/      # Twig views
│   └── routes.php      # Route definitions
├── public/
│   ├── index.php       # Slim entry point
│   └── js/             # Frontend scripts
├── database/           # schema.sql (structure), seed.sql (test data), checks.sql (consistency)
├── compose.yaml        # Local environment: app, MySQL, MongoDB
├── Dockerfile          # Image used both locally and on Render
└── .env.example        # Local values to copy into .env
```

---

## Local Setup

Requires Docker with Compose v2. No PHP, MySQL or MongoDB to install.

```bash
git clone https://github.com/theWQLker/Ecoridepool-Ride
cd Ecoridepool-Ride
cp .env.example .env
docker compose up
```

Then open http://localhost:8080. `http://localhost:8080/health` should answer `{"status":"ok","mysql":"ok","mongodb":"ok"}`.

- The app container is built from the same `Dockerfile` as production (Apache + PHP 8.2), so local and production run the identical image.
- `app/` and `public/` are mounted: code changes show without a rebuild. After a `composer.json` change, run `docker compose build`.
- MySQL is created on first start from `database/schema.sql`, then filled by `database/seed.sql`. Trip dates are relative to that day. To reset the database: `docker compose down -v`, then `docker compose up`.
- `.env` holds local-only values and is never committed.

The seeded local database already contains the demo accounts listed below.

---

## Demo Accounts

The test dataset ships with known accounts, one set per role, so every user journey can be tried. All data is fictional.

| Role | Login (email) | Password |
|---|---|---|
| Passenger | `user1@ecoride.com` … `user8@ecoride.com` | `password123` |
| Driver | `driver1@ecoride.com` … `driver4@ecoride.com` | `driverpass` |
| Employee | `employee1@ecoride.com` | provided to the jury in the project file |
| Admin | `admin1@ecoride.com`, `admin2@ecoride.com` | provided to the jury in the project file |

The employee and admin passwords of the online instance are not published: these roles moderate reviews, resolve disputes and suspend accounts, and the public demo must stay intact until the exam.

### Seeding the accounts

`scripts/seed_users.php` inserts 16 demo accounts (the ones above, plus `employee2@ecoride.com`) into an existing `users` table (passwords hashed with bcrypt). It connects with the same environment variables as the application: `DB_HOST`, `DB_PORT` (default 3306), `DB_NAME`, `DB_USER`, `DB_PASS`, and `DB_SSL` (TLS by default, as TiDB Cloud requires; set it to `0` for a local MySQL).

```bash
composer install
# with the DB_* variables set in your shell
php scripts/seed_users.php
```

Run it on an empty `users` table: emails are unique, so a second run stops at the first existing account.

---

## What I Learned

- Dual-database architecture (relational + document) and when to use each
- MVC pattern with Slim's routing and middleware system
- Role-based access control across three user types
- Containerised cloud deployment (Docker on Render) with environment-based configuration
- Migrating from shared hosting (AlwaysData) to TiDB Cloud Serverless

---

## Roadmap

- PHPUnit test coverage
- Email notifications via SMTP
- Stripe payment integration
