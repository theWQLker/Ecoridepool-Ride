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
- **One account to drive and ride** — a driver also books seats on other drivers' trips; a passenger applies from the profile page with a first vehicle and a required box certifying a valid driving licence and an insured car, and an employee approves or rejects with a reason; signing up directly as a driver is immediate and asks for the same details
- **Trip management** — drivers create trips, edit them while nobody has booked, start them, confirm arrival or cancel
- **Booking system** — passengers and drivers search, filter, and join trips; booking runs in one locked transaction
- **Cancellation** — a passenger or the driver cancels before the trip starts, every passenger gets a full refund
- **Passenger validation** — the driver is paid once the passenger confirms the trip went well; if there was a problem, credits stay on hold until an employee pays the driver or refunds the passenger
- **Email notifications** — passengers are notified on arrival and when the driver cancels (SMTP, optional)
- **Credits** — 20 at sign-up, free kilometres, simulated top-up, history of every movement, eco bonus on electric trips
- **Vehicles** — drivers add several vehicles and delete unused ones
- **Role-based areas** — drivers publish and run their trips; employees review driver applications, reports and reviews; admins search accounts, change roles, suspend, create employees and read the statistics. Every important action is confirmed in the page and works without JavaScript
- **Search** — filter by departure, destination, date, free seats, price, duration, driver rating, and eco-friendly cars (electric or hybrid); when a day has no trip, the closest date is offered
- **Preference management** — MongoDB-backed user preferences
- **Input rules** — checked on the server, one class for every new account; a failed login never says whether the account exists
- **Reviews and moderation** — passengers review drivers, employees approve or reject reviews (MySQL)

---

## Architecture

```
Ecoridepool-Ride/
├── app/
│   ├── Controllers/    # One controller per area (users, trips, bookings, reviews, admin, employee)
│   ├── Models/         # SQL queries, one class per table
│   ├── Services/       # Business rules (credits, bookings, accounts, reviews, vehicles) and database connections
│   ├── templates/      # Twig views
│   └── routes.php      # Route definitions
├── public/
│   ├── index.php       # Slim entry point
│   └── js/             # Frontend scripts
├── database/           # schema.sql, seed.sql (test data), seed-demo.sql (demo data), decaler-dates.sql (moves demo dates to today), checks.sql (consistency), backup.sh, restore.sh, migrations for an existing database
├── tests/              # PHPUnit: rules without a database, user journeys with MySQL
├── .github/workflows/  # The same tests on every pull request
├── compose.test.yaml   # Tests and their throwaway database
├── compose.yaml        # Local environment: app, MySQL, MongoDB, Mailpit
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
- Emails sent by the app are caught by Mailpit and never delivered: read them at http://localhost:8025.
- `app/` and `public/` are mounted: code changes show without a rebuild. After a `composer.json` change (PHPMailer was added in December 2026), run `docker compose up --build`.
- MySQL is created on first start from `database/schema.sql`, then filled by `database/seed.sql` and `database/seed-demo.sql`. Trip dates are relative to that day. To reset the database, for example after a schema change: `docker compose down -v`, then `docker compose up`.
- `.env` holds local-only values and is never committed.

The seeded local database already contains the demo accounts listed below. `user6` has a pending driver application, `user7` a rejected one. The full set is 45 accounts, 80 trips and 50 reviews.

---

## Tests

Requires Docker only, no PHP and no `.env`.

```bash
docker compose -f compose.test.yaml run --rm --build tests
```

112 PHPUnit tests: input and credit rules, then login, sign-up, search, trips, bookings, roles and the admin area on a real MySQL 8.0 database. That database is separate from the local one and lives in memory; the tests refuse to start on any other. GitHub runs them on every pull request to `dev` and `main`, with a dependency audit and a build of the production image. To stop the test database afterwards: `docker compose -f compose.test.yaml down`.

What they cover, and what they don't (in French): [docs/technique/securite-comptes.md](docs/technique/securite-comptes.md).

---

## Demo Accounts

The test dataset ships with known accounts, one set per role, so every user journey can be tried. All data is fictional. These short passwords predate the current rule: a new account needs 12 characters with a lowercase letter, an uppercase letter, a digit and a symbol.

| Role | Login (email) | Password |
|---|---|---|
| Passenger | `user1@ecoride.com` … `user8@ecoride.com` | `password123` |
| Driver, who can also book | `driver1@ecoride.com` … `driver4@ecoride.com` | `driverpass` |
| Employee | `employee1@ecoride.com` | provided to the jury in the project file |
| Admin | `admin1@ecoride.com`, `admin2@ecoride.com` | provided to the jury in the project file |

The employee and admin passwords of the online instance are not published: these roles moderate reviews, resolve disputes and suspend accounts, and the public demo must stay intact until the exam.

A few more accounts, each ready to show one case. Same password as the passengers:

| Login (email) | What it shows |
|---|---|
| `pauline.renard@example.com` | 23 credits: refused for a 24-credit trip, accepted at 22 |
| `clara.teissier@example.com` | just signed up, empty lists |
| `manon.lefort@example.com` | suspended, login refused |
| `louis.chevrel@example.com` | a finished trip to confirm |
| `lucie.fabre@example.com` | a full credit history |
| `nicolas.perrin@example.com` | a new driver with no rating, who also books as a passenger |
| `julie.carpentier@example.com` | a driver with a trip under way |

For the search filters, look for Lyon to Paris, 45 days after the data was loaded: six trips, and each filter gives a different result. Every account and its reason (in French): [docs/technique/donnees-demo.md](docs/technique/donnees-demo.md).

### Where the accounts come from

`database/seed.sql` creates the accounts of the first table (plus `employee2@ecoride.com`) with their vehicles, trips, bookings, reviews and credit movements. `database/seed-demo.sql` adds the others. Passwords are stored as bcrypt hashes. The scripts expect an empty database created by `database/schema.sql`; Docker runs all three on first start.

To try the admin or employee screens locally, give the role to a passenger account, then log in with it:

```bash
docker compose exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE" -e "UPDATE users SET role = \"admin\" WHERE email = \"user8@ecoride.com\""'
```

---

## Database

Seven tables, with foreign keys and constraints. Design, diagrams and decisions (in French): [docs/technique/bdd-schema.md](docs/technique/bdd-schema.md). Use cases and sequence diagrams: [docs/conception/README.md](docs/conception/README.md).

```bash
# Consistency checks, 0 expected on every line of the first two tables
docker compose exec -T mysql sh -c 'mysql -t -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < database/checks.sql

# Backup into ./backups (ignored by Git), then restore
docker compose run --rm db-tools backup.sh
docker compose run --rm db-tools restore.sh <file> --ecraser
```

The checks also hold after using the application: every balance change writes its line in `credit_movements` in the same transaction. The business rules (price, commission, eco bonus) and the booking test cases are described in [docs/technique/model-layer.md](docs/technique/model-layer.md), the trip statuses and cancellation in [docs/technique/cycle-de-vie-trajet.md](docs/technique/cycle-de-vie-trajet.md), passenger validation, disputes and emails in [docs/technique/validation-passager.md](docs/technique/validation-passager.md), driving and booking with one account in [docs/technique/double-role.md](docs/technique/double-role.md), driver applications in [docs/technique/validation-conducteur.md](docs/technique/validation-conducteur.md), and what was removed as unused in [docs/technique/nettoyage.md](docs/technique/nettoyage.md) (in French).

A database created before passenger validation is updated with `database/migration-validation-passager.sql`, then `database/migration-validation-conducteur.sql` for driver applications and `database/migration-nettoyage.sql`, which drops the unused licence number column; follow sections 10 to 12 of [docs/deploiement.md](docs/deploiement.md). Section 13 loads the demo data online and moves its dates before a presentation.

---

## What I Learned

- Dual-database architecture (relational + document) and when to use each
- MVC pattern with Slim's routing and middleware system
- Role-based access control across three user types
- Containerised cloud deployment (Docker on Render) with environment-based configuration
- Migrating from shared hosting (AlwaysData) to TiDB Cloud Serverless

---

## Roadmap

- Login attempt limit
- Stripe payment integration
