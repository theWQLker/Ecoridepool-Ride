# EcoRidePool — Carpooling Platform

A mobile-first carpooling web application built with Slim PHP, MySQL, and MongoDB. Drivers can create and manage trips; passengers can search, filter, and book in real time. Deployed on Heroku.

**Live demo:** https://ecoride-mirror-1-fcd84d9225d6.herokuapp.com/

---

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8, Slim Framework 4 |
| Relational DB | MySQL 5.7 — trips, users, bookings |
| Document DB | MongoDB 4.4 — user preferences, reviews |
| Frontend | Twig templates, vanilla JS |
| Deployment | Heroku |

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
- Cloud deployment with environment-based configuration on Heroku
- Migrating from shared hosting (AlwaysData) to TiDB Cloud Serverless

---

## Roadmap

- PHPUnit test coverage
- Email notifications via SMTP
- Stripe payment integration
