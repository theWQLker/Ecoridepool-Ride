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
- **Trip management** — full CRUD for drivers (create, edit, cancel trips)
- **Booking system** — passengers search, filter, and join trips
- **Role-based dashboards** — separate views for Admin, Driver, and Passenger
- **Advanced search** — filter by price, duration, eco-friendliness
- **Preference management** — MongoDB-backed user preferences and reviews

---

## Architecture

```
ecoride-slim/
├── app/
│   ├── Controllers/    # Business logic per role (Admin, Driver, Passenger)
│   ├── templates/      # Twig views
│   ├── routes.php      # Route definitions
│   └── mongodb.php     # MongoDB connection
├── public/
│   ├── index.php       # Slim entry point
│   └── js/             # Frontend scripts
├── vendor/             # Composer dependencies
├── ecoride_dump.sql    # MySQL schema + seed data
└── ecoride_mongo_backup/
```

---

## Local Setup

```bash
git clone https://github.com/theWQLker/Ecoridepool-Ride
cd Ecoridepool-Ride
composer install

# Import MySQL dump
mysql -u user -p ecoride < ecoride_dump.sql

# Import MongoDB backup
mongorestore --db ecoride ecoride_mongo_backup/

php -S localhost:8000 -t public
```

Demo credentials are available on request.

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
