# 🎟️ Hypegate

[![PHP](https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Symfony](https://img.shields.io/badge/Symfony-7.4-000000?logo=symfony&logoColor=white)](https://symfony.com/)
[![MySQL](https://img.shields.io/badge/MySQL-8.0%2B-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Bootstrap](https://img.shields.io/badge/Bootstrap-5.3-7952B3?logo=bootstrap&logoColor=white)](https://getbootstrap.com/)
[![Tests](https://img.shields.io/badge/PHPUnit-115%20tests%20%7C%20681%20assertions-22c55e)](#testing--quality-assurance)
[![Security](https://img.shields.io/badge/CSP-Enforced%20(Nonce)-8b5cf6)](#security-architecture)

**Hypegate** is a security-hardened event discovery and ticketing platform built with **Symfony 7.4**, **PHP 8.3**, **MySQL 8**, **EasyAdmin**, and **Symfony AssetMapper + Stimulus + Turbo**. Designed for Tunisia's live-event ecosystem (concerts, tech meetups, sports, and culture), it pairs a modern storefront with strict OWASP-aligned security controls and an automated PHPUnit test suite.

---

## Table of Contents

1. [Core Capabilities](#core-capabilities)
2. [Architecture Overview](#architecture-overview)
3. [Security Architecture](#security-architecture)
4. [Tech Stack](#tech-stack)
5. [Project Structure](#project-structure)
6. [Local Installation](#local-installation)
7. [Testing & Quality Assurance](#testing--quality-assurance)
8. [Production Asset Build](#production-asset-build)
9. [Git Workflow & Branching Model](#git-workflow--branching-model)
10. [Team](#team)

---

## Core Capabilities

### Customer Storefront
- **Discovery & Multi-Criteria Search (`/`, `/events`):** Full-text search across titles and descriptions combined with category, city, date-range (`from` / `to`), maximum price (TND), minimum remaining seats, and availability filters. Filter state is preserved in URL query parameters across pagination.
- **Event Detail & Ticket Selection (`/events/{slug}`):** Poster showcase with automatic fallback, venue and schedule breakdown, sticky booking summary, real-time remaining stock per ticket tier, and an interactive `− / +` quantity stepper with live TND subtotal calculation.
- **Session Cart & Instant Checkout (`/cart`):** Stock-validated session cart with live navbar badge (`cart_count()`), quantity updates, item removal, and atomic reservation confirmation that generates unique reservation references and per-ticket codes.
- **Digital QR Tickets (`/reservations`):** Each confirmed ticket renders a scannable QR code (`endroid/qr-code`) and a one-click copyable ticket code. Customers can cancel eligible reservations prior to event start, automatically restoring ticket inventory.
- **Account Management (`/register`, `/login`, `/profile`, `/reset-password`):** Email verification workflow with signed links and throttled resend, password reset via single-use hashed tokens, profile updates, password change, and disabled-account session revocation.
- **Accessible Interactive UI:** Dark/light theme switch persisted in `localStorage` with `prefers-color-scheme` support, spotlight-cutout interactive guided tour, scroll-reveal transitions (`prefers-reduced-motion` aware), and zero inline JavaScript or CSS.

### Admin Back-Office (`/admin`)
- Powered by **EasyAdmin**, restricted strictly to `ROLE_ADMIN`.
- Full CRUD management for **Categories**, **Venues**, **Events** (including poster image uploads), **Ticket Types**, **Reservations** (with CSRF-protected admin cancellation), and **Customers** (enable/disable accounts with immediate session invalidation).

---

## Architecture Overview

```mermaid
flowchart LR
    Browser["Browser (Bootstrap 5.3 + Stimulus + Turbo)"]
    CSP["SecurityHeadersSubscriber\n(Nonce CSP, COOP, HSTS, Permissions-Policy)"]
    Controllers["Symfony Controllers\n(Storefront, Cart, Reservations, Profile, EasyAdmin)"]
    Services["Domain Services & Voters\n(CartService, ReservationService, ReservationVoter)"]
    ORM["Doctrine ORM\n(MySQL 8 — Integer Millimes Pricing)"]

    Browser <--> CSP
    CSP <--> Controllers
    Controllers --> Services
    Services --> ORM
```

### Engineering Highlights
- **Integer Millimes Monetary Model:** All ticket prices and reservation totals are stored as integer millimes (`10000` = `10.000 TND`) in MySQL and PHP to prevent binary floating-point rounding drift. Formatting to 3 decimal places occurs exclusively at the presentation layer.
- **Zero-Build-Step Frontend:** Uses Symfony **AssetMapper** (`importmap.php`) and native ES modules with **Stimulus** controllers (`tour`, `quantity`, `copy`, `spotlight`, `reveal`, `theme`, `confirm`, `image-fallback`, `password-visibility`, `csrf-protection`)—no Node.js bundler required.

---

## Security Architecture

| Control | Implementation |
|---|---|
| **Content-Security-Policy (CSP)** | Enforced `Content-Security-Policy` with per-request cryptographic nonces on `script-src` and `style-src`; zero `unsafe-inline` or `unsafe-eval`; `object-src 'none'`; `frame-ancestors 'none'`. |
| **Transport & Browser Headers** | `Cross-Origin-Opener-Policy: same-origin`, `Permissions-Policy`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, and HTTPS-only `Strict-Transport-Security` (HSTS). |
| **CSRF Protection** | Action- and entity-scoped CSRF tokens (`cart_add_{id}`, `cancel_reservation_{ref}`, `customer-status-{id}`, etc.) plus Symfony double-submit Turbo CSRF protection. |
| **Authorization** | Role-based access (`ROLE_USER`, `ROLE_ADMIN`), fine-grained `ReservationVoter` (`VIEW`, `CANCEL`), and `EnabledUserChecker` + `DisabledCustomerSessionSubscriber` to immediately lock out disabled accounts. |
| **Password & Session Hygiene** | Symfony `auto` password hashing, `PasswordStrength` + `NotCompromisedPassword` validation, single-use hashed password-reset tokens stored in session (never leaked via Referer), and CRC32C-masked session serialization. |

---

## Tech Stack

- **Backend:** PHP 8.3, Symfony 7.4, Doctrine ORM 3, EasyAdmin 4
- **Database:** MySQL 8.0+ (`utf8mb4`)
- **Frontend:** Twig, Bootstrap 5.3, Symfony UX Turbo, Stimulus, AssetMapper
- **Utilities:** `endroid/qr-code`, `symfonycasts/verify-email-bundle`, `symfonycasts/reset-password-bundle`
- **Testing & CI:** PHPUnit 12, Symfony WebTestCase, GitHub Actions CI

---

## Project Structure

```text
Hypegate/
├── .github/                  # CI workflow, PR template, issue templates, CODEOWNERS
├── assets/
│   ├── controllers/          # CSP-safe Stimulus controllers (tour, quantity, copy, theme, ...)
│   └── styles/app.css        # Theme tokens, glassmorphism, responsive layout & polish
├── config/                   # Symfony packages, routes, services, security config
├── migrations/               # Doctrine MySQL schema migrations
├── public/uploads/           # Event posters (gitignored except .gitkeep)
├── src/
│   ├── Controller/           # Storefront, Account, Cart, Reservation & Admin controllers
│   ├── DataFixtures/         # Deterministic demo seed data (fake data only)
│   ├── Entity/               # Doctrine entities & enums
│   ├── EventSubscriber/      # Security headers (CSP nonce) & disabled-account enforcement
│   ├── Form/                 # Symfony Form types & validation constraints
│   ├── Repository/           # Custom Doctrine query builders (search & pagination)
│   ├── Security/             # Voters & UserChecker
│   └── Service/              # Cart, Reservation & QR generation services
├── templates/                # Twig layouts, storefront views, emails & admin overrides
└── tests/                    # 115 PHPUnit unit, functional & security tests
```

---

## Local Installation

### Prerequisites
- **PHP 8.3+** with extensions: `pdo_mysql`, `intl`, `gd`, `mbstring`, `xml`
- **MySQL 8.0+** (e.g., via Laragon, Docker, or native MySQL)
- **Composer 2.x** and **Symfony CLI**

### Setup Steps

```bash
# 1. Clone the repository
git clone https://github.com/Rami-Boubakri/Hypegate.git
cd Hypegate

# 2. Install PHP dependencies
composer install
```

Create a local environment file `.env.local` (gitignored — never commit secrets):

```dotenv
APP_SECRET=replace_with_a_random_32_char_hex_secret
DATABASE_URL="mysql://root:@127.0.0.1:3306/hypegate?serverVersion=8.4.3&charset=utf8mb4"
MAILER_DSN=smtp://127.0.0.1:1025
HYPEGATE_DEMO_ADMIN_PASSWORD="ChangeMe!2026"
```

Initialize the database, load demo fixtures, and start the local server:

```bash
symfony console doctrine:database:create
symfony console doctrine:migrations:migrate --no-interaction
symfony console doctrine:fixtures:load --no-interaction
symfony serve -d
```

Open `https://127.0.0.1:8000` (or `http://127.0.0.1:8000`) in your browser.

---

## Testing & Quality Assurance

Every pull request runs automatically on GitHub Actions CI. To run the full suite locally:

```bash
# Validate all Twig templates
symfony console lint:twig templates

# Run all 115 PHPUnit tests (681 assertions)
php bin/phpunit
```

---

## Production Asset Build

To verify the production asset compilation pipeline:

```bash
symfony console asset-map:compile --env=prod
symfony console cache:clear --env=prod
```

> **Local development note:** After testing a production compile locally, remove `public/assets` so Symfony serves live AssetMapper files again:
> ```bash
> rm -rf public/assets && symfony console cache:clear
> ```

---

## Git Workflow & Branching Model

- **`main`** — Production-ready stable release branch.
- **`develop`** — Integration branch for verified features and fixes.
- **`feat/<name>` / `fix/<name>` / `docs/<name>`** — Short-lived working branches merged into `develop` via reviewed Pull Requests with green CI.

---

## Team

- **Rami Boubakri** ([@Rami-Boubakri](https://github.com/Rami-Boubakri)) — Client storefront, authentication & profile flows, security hardening (CSP/headers/tests), and UI/UX interactivity.
- **Rayen Haouas** ([@RayenHaouas](https://github.com/RayenHaouas)) — Admin back-office (EasyAdmin), database schema & migrations, fixtures, and back-office reservation/customer management.

---

*Academic engineering project — all seeded events, venues, and accounts use synthetic demo data.*