# 🎟️ Hypegate

[![PHP](https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Symfony](https://img.shields.io/badge/Symfony-7.4-000000?logo=symfony&logoColor=white)](https://symfony.com/)
[![MySQL](https://img.shields.io/badge/MySQL-8.0%2B-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Bootstrap](https://img.shields.io/badge/Bootstrap-5.3-7952B3?logo=bootstrap&logoColor=white)](https://getbootstrap.com/)
[![Tests](https://img.shields.io/badge/PHPUnit-241%20tests%20%7C%201472%20assertions-22c55e)](#testing--quality-assurance)
[![Security](https://img.shields.io/badge/CSP-Enforced%20(Nonce)-8b5cf6)](#security-architecture)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

**Hypegate** is a security-hardened event discovery and ticketing platform built with **Symfony 7.4**, **PHP 8.3**, **MySQL 8**, **EasyAdmin 5**, and **Symfony AssetMapper + Stimulus + Turbo**. Designed for Tunisia's live-event scene (concerts, tech meetups, sports and culture), it pairs a modern storefront with strict OWASP-aligned security controls and an automated PHPUnit test suite.

Current version: **1.1.0**. See the [CHANGELOG](CHANGELOG.md) for what changed in each release.

![Hypegate home page](docs/screenshots/home.png)

---

## Table of Contents

1. [Core Capabilities](#core-capabilities)
2. [Screenshots](#screenshots)
3. [Architecture Overview](#architecture-overview)
4. [Security Architecture](#security-architecture)
5. [Tech Stack](#tech-stack)
6. [Project Structure](#project-structure)
7. [Local Installation](#local-installation)
8. [Demo Accounts](#demo-accounts)
9. [Emails in Development (Mailpit)](#emails-in-development-mailpit)
10. [Testing & Quality Assurance](#testing--quality-assurance)
11. [Production Asset Build](#production-asset-build)
12. [Git Workflow & Branching Model](#git-workflow--branching-model)
13. [Changelog](#changelog)
14. [Team](#team)
15. [License](#license)

---

## Core Capabilities

### Customer Storefront
- **Discovery & Multi-Criteria Search (`/`, `/events`):** Full-text search across titles and descriptions combined with category, city, date range (`from` / `to`), maximum price (TND), minimum remaining seats and availability filters. Filter state is kept in the URL query across pagination.
- **Event Detail & Ticket Selection (`/events/{slug}`):** Poster with automatic fallback, venue and schedule, sticky booking summary, live remaining stock per ticket tier, and a `− / +` quantity stepper with a live TND subtotal.
- **Session Cart & Checkout (`/cart`):** Stock-checked session cart with a navbar badge, quantity stepper, item removal and "empty cart" behind a themed confirmation modal. Checkout locks the ticket rows and confirms the reservation atomically, generating a unique reference and one code per ticket.
- **Digital QR Tickets (`/reservations`):** Each confirmed ticket shows a scannable QR code (`endroid/qr-code`) and a copyable ticket code. Customers can cancel eligible reservations before the event starts; the tickets go back on sale.
- **Account Management (`/register`, `/login`, `/profile`, `/reset-password`):**
  - Sign-up sends a branded confirmation email. **Clicking the link confirms the address and signs the new user in** (once: using the same link again just sends you to the login page).
  - Resend the confirmation email from the profile, cart or home banner (rate-limited).
  - Password reset with single-use hashed tokens, profile edit and password change.
  - Disabled accounts cannot sign in, and an open session ends on the next request.
- **Accessible, CSP-safe UI:** Dark/light theme (saved in `localStorage`, follows `prefers-color-scheme`), an interactive guided tour, scroll-reveal effects that respect `prefers-reduced-motion`, ARIA labels on icon-only buttons, `aria-current` on the active nav link, and **zero inline JavaScript or CSS**.
- **Themed error pages:** 403, 404, 500 and a generic error page that match the site design. The 500 page does not touch the database, so it still renders when the database is down.

### Admin Back-Office (`/admin`)
- Powered by **EasyAdmin 5**, restricted to `ROLE_ADMIN`.
- CRUD for **Categories**, **Venues**, **Events** (poster uploads), **Ticket Types**, **Reservations** and **Customers**.
- **Dashboard** with sales and reservation statistics.
- **Customer enable / disable** with immediate session invalidation (CSRF-protected, admins cannot be disabled).
- **Admin reservation cancellation** (CSRF-protected), giving the tickets back to stock.
- **Confirmation modals** before every destructive admin action (disable, enable, cancel), the same themed modal as the storefront.
- **Delete guards:** a category, venue or event that is still in use cannot be deleted.
- **Friendly validation:** emptying a required date or number field (start/end date, price, capacity, quantity) shows a form error instead of a server error.

### Rate Limits

| What | Limit | Where |
|---|---|---|
| Login attempts | 5 per 15 minutes per username + IP | `config/packages/security.yaml` (`login_throttling`) |
| New accounts (sign-up) | 5 per hour per IP, sliding window. Only successful sign-ups count, typos do not. Over the limit: HTTP 429 with a message. | `config/packages/rate_limiter.yaml` (`registration`) |
| Resend confirmation email | 3 per 15 minutes per user, sliding window | `config/packages/rate_limiter.yaml` (`verification_resend`) |
| Password reset requests | 1 per hour per account (`throttle_limit`), links valid 1 hour | `config/packages/reset_password.yaml` |

---

## Screenshots

All data on these screens is fake demo data from the fixtures.

| Storefront | |
|---|---|
| ![Events catalogue with filters](docs/screenshots/events.png) | ![Event detail with ticket stepper](docs/screenshots/event-detail.png) |
| Events catalogue and filters | Event detail and ticket stepper |
| ![Themed confirmation modal](docs/screenshots/confirm-modal.png) | ![My tickets](docs/screenshots/my-tickets.png) |
| Themed confirmation modal | My tickets |
| ![Ticket with QR code](docs/screenshots/ticket-qr.png) | ![404 error page](docs/screenshots/error-404.png) |
| Ticket with QR code | Themed 404 page |

| Back-office and emails | |
|---|---|
| ![Admin dashboard](docs/screenshots/admin-dashboard.png) | ![Admin customer detail](docs/screenshots/admin-customer.png) |
| Admin dashboard | Customer detail with enable / disable |
| ![Admin confirmation modal](docs/screenshots/admin-confirm-modal.png) | ![Branded confirmation email](docs/screenshots/email-confirmation.png) |
| Admin confirmation modal | Branded confirmation email |

---

## Architecture Overview

```mermaid
flowchart LR
    Browser["Browser (Bootstrap 5.3 + Stimulus + Turbo)"]
    CSP["SecurityHeadersSubscriber\n(Nonce CSP, COOP, HSTS, Permissions-Policy)"]
    Controllers["Symfony Controllers\n(Storefront, Cart, Reservations, Profile, EasyAdmin)"]
    Services["Domain Services & Voters\n(CartService, CheckoutService, TicketStockService, ReservationVoter)"]
    ORM["Doctrine ORM\n(MySQL 8, integer millimes pricing)"]

    Browser <--> CSP
    CSP <--> Controllers
    Controllers --> Services
    Services --> ORM
```

### Engineering Highlights
- **Integer millimes money model:** Prices and totals are stored as integer millimes (`10000` = `10.000 TND`) to avoid floating-point rounding drift. Formatting to 3 decimals happens only in the templates.
- **Stock safety:** `CheckoutService` locks the ticket type rows (`SELECT ... FOR UPDATE` on MySQL) while confirming a reservation, and `TicketStockService` takes and releases tickets from the current database values, so stock never goes negative.
- **No build step frontend:** Symfony **AssetMapper** (`importmap.php`) and native ES modules with **Stimulus** controllers (`tour`, `quantity`, `copy`, `spotlight`, `reveal`, `theme`, `confirm`, `image-fallback`, `password-visibility`, `csrf-protection`). No Node.js bundler needed.
- **Branded emails:** Confirmation and reset-password emails share one layout (`templates/emails/_layout.html.twig`) with a call-to-action button, a fallback link and a footer. Inline styles are used **only** in email templates, because mail clients ignore stylesheets.

---

## Security Architecture

| Control | Implementation |
|---|---|
| **Content-Security-Policy (CSP)** | Enforced CSP with a per-request nonce on `script-src` and `style-src`; no `unsafe-inline` or `unsafe-eval`; `object-src 'none'`; `frame-ancestors 'none'`. The EasyAdmin layout reuses the same nonce for its import map. |
| **Browser headers** | `Cross-Origin-Opener-Policy: same-origin`, `Permissions-Policy`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, and `Strict-Transport-Security` (HSTS) on HTTPS requests. |
| **CSRF protection** | Action- and entity-scoped CSRF tokens (`cart_add_{id}`, `cancel_reservation_{ref}`, `customer-status-{id}`, …) plus Symfony's double-submit CSRF protection for Turbo forms. |
| **Authorization** | Roles (`ROLE_USER`, `ROLE_ADMIN`), `ReservationVoter` (`VIEW`, `CANCEL`), and `EnabledUserChecker` + `DisabledCustomerSessionSubscriber` to lock out disabled accounts immediately. |
| **Signed email links** | The confirmation link is signed and expires; the user id is part of the signature, so a tampered or swapped link is rejected. A disabled account is confirmed but never signed in. |
| **Passwords & sessions** | Symfony `auto` hashing, `PasswordStrength` + `NotCompromisedPassword` validation, single-use hashed reset tokens kept out of the URL after the first request, and rate limits (see [Rate Limits](#rate-limits)). |

---

## Tech Stack

- **Backend:** PHP 8.3, Symfony 7.4, Doctrine ORM 3, EasyAdmin 5
- **Database:** MySQL 8.0+ (`utf8mb4`)
- **Frontend:** Twig, Bootstrap 5.3, Symfony UX Turbo, Stimulus, AssetMapper
- **Libraries:** `endroid/qr-code`, `symfonycasts/verify-email-bundle`, `symfonycasts/reset-password-bundle`, Symfony Rate Limiter
- **Testing & CI:** PHPUnit 12, Symfony WebTestCase, GitHub Actions (MySQL 8 service, `composer audit`, Twig/YAML/container lint, schema validation)

---

## Project Structure

```text
Hypegate/
├── .github/                  # CI workflow, PR template, CODEOWNERS
├── assets/
│   ├── controllers/          # CSP-safe Stimulus controllers (tour, quantity, confirm, theme, ...)
│   ├── styles/               # app.css (theme, layout) and confirm.css (admin modal)
│   ├── app.js                # Storefront entry point
│   └── admin.js              # EasyAdmin entry point (confirm modal only)
├── config/                   # Symfony packages, routes, services, security, rate limiters
├── docs/screenshots/         # Screenshots used in this README
├── migrations/               # Doctrine MySQL schema migrations
├── public/uploads/           # Event posters (gitignored except .gitkeep)
├── src/
│   ├── Controller/           # Storefront, account, cart, reservation and Admin/ (EasyAdmin) controllers
│   ├── DataFixtures/         # Demo seed data (fake data only)
│   ├── Entity/               # Doctrine entities and enums
│   ├── EventSubscriber/      # Security headers (CSP nonce) and disabled-account enforcement
│   ├── Form/                 # Symfony form types
│   ├── Repository/           # Doctrine query builders (search and pagination)
│   ├── Security/             # EmailVerifier, EnabledUserChecker, ReservationVoter
│   └── Service/              # CartService, CheckoutService, TicketStockService, TicketQrGenerator
├── templates/                # Twig views, emails/, error pages (bundles/TwigBundle) and EasyAdmin overrides
├── tests/                    # 241 PHPUnit unit, functional and security tests
├── CHANGELOG.md
└── LICENSE
```

---

## Local Installation

### Prerequisites
- **PHP 8.3+** with extensions: `pdo_mysql`, `intl`, `gd`, `mbstring`, `xml`
- **MySQL 8.0+** (Laragon, Docker or native)
- **Composer 2.x** and **Symfony CLI**
- Optional: **Mailpit** to read emails locally (see below)

### Setup Steps

```bash
# 1. Clone the repository
git clone https://github.com/Rami-Boubakri/Hypegate.git
cd Hypegate

# 2. Install PHP dependencies
composer install
```

Create `.env.local` (gitignored, never commit it). Example values only:

```dotenv
APP_SECRET=replace_with_a_random_32_char_hex_secret
DATABASE_URL="mysql://root:@127.0.0.1:3306/hypegate?serverVersion=8.4.3&charset=utf8mb4"
MAILER_DSN=smtp://127.0.0.1:1025
HYPEGATE_DEMO_ADMIN_PASSWORD="choose-your-own-admin-password"
```

Create the database, load the demo data and start the server:

```bash
symfony console doctrine:database:create
symfony console doctrine:migrations:migrate --no-interaction
symfony console doctrine:fixtures:load --no-interaction
symfony serve -d
```

Open `https://127.0.0.1:8000` (or `http://127.0.0.1:8000`).

---

## Demo Accounts

`doctrine:fixtures:load` creates these accounts. All of them are fake.

| Account | Email | Password | Notes |
|---|---|---|---|
| Customer | `john.doe@example.com` | `Hypegate#Test2026!` | Has a confirmed reservation (`EVT-JOHN01`) |
| Other customers | `jane.doe@`, `alice.smith@`, `yasmine.benali@`, `mehdi.trabelsi@`, `sarah.khelifi@example.com` | `Hypegate#Test2026!` | Reservations for the dashboard and My tickets |
| Unconfirmed customer | `bob.martin@example.com` | `Hypegate#Test2026!` | Email not confirmed: can sign in and fill a cart, but cannot check out |
| Administrator | `admin@example.com` | value of `HYPEGATE_DEMO_ADMIN_PASSWORD` | Only created when that variable is set |

The admin password is **not** stored in the repository. The fixtures read `HYPEGATE_DEMO_ADMIN_PASSWORD` from the environment (`.env.local` or a real environment variable). If it is empty or missing, no admin account is created. Change it, then run `doctrine:fixtures:load` again.

---

## Emails in Development (Mailpit)

[Mailpit](https://mailpit.axllent.org/) catches every email the app sends and shows it in a web inbox.

1. Start Mailpit (`mailpit`, or `docker run -d -p 8025:8025 -p 1025:1025 axllent/mailpit`).
2. Set `MAILER_DSN=smtp://127.0.0.1:1025` in `.env.local`.
3. Open the inbox at `http://127.0.0.1:8025`.

To try the sign-up flow:

1. Register at `/register` with any fake address (5 sign-ups per hour per IP).
2. Open the "Confirm your email" message in Mailpit and click **Confirm my email**.
3. You are confirmed **and signed in** straight away. The link works once; opening it again sends you to the login page.
4. Lost the email? Sign in and use **Resend verification email** (on the profile, cart or home page banner; 3 per 15 minutes).

"Forgot password" sends a branded reset email the same way.

---

## Testing & Quality Assurance

Every pull request runs on GitHub Actions CI against a MySQL 8 service. To run the checks locally:

```bash
# Templates, config and container
symfony console lint:twig templates
symfony console lint:yaml config
symfony console lint:container

# Full PHPUnit suite: 241 tests, 1472 assertions on MySQL
symfony console cache:clear --env=test
php bin/phpunit
```

The suite covers the storefront, cart and checkout (stock and row locking), reservations and QR tickets, registration, email confirmation and auto sign-in, password reset, profile, disabled accounts, every admin CRUD page and action, rate limits, security headers, error pages, branded emails and accessibility attributes.

---

## Production Asset Build

```bash
symfony console asset-map:compile --env=prod
symfony console cache:clear --env=prod
```

> **Local development note:** After a production compile, remove `public/assets` so Symfony serves live AssetMapper files again:
> ```bash
> rm -rf public/assets && symfony console cache:clear
> ```

---

## Git Workflow & Branching Model

- **`main`**: stable release branch, tagged (`v1.0.0`, `v1.1.0`, …).
- **`develop`**: integration branch for reviewed features and fixes.
- **`feat/<name>`, `fix/<name>`, `test/<name>`, `chore/<name>`, `docs/<name>`**: short-lived branches merged into `develop` through pull requests with green CI. A release is a pull request from `develop` into `main`, then a tag and a GitHub Release.

Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/).

---

## Changelog

All notable changes are listed in [CHANGELOG.md](CHANGELOG.md), following [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/).

---

## Team

- **Rami Boubakri** ([@Rami-Boubakri](https://github.com/Rami-Boubakri)): storefront, authentication and profile flows, security hardening (CSP, headers, tests) and UI/UX.
- **Rayen Haouas** ([@RayenHaouas](https://github.com/RayenHaouas)): admin back-office (EasyAdmin), database schema and migrations, fixtures, and back-office reservation and customer management.

---

## License

Released under the [MIT License](LICENSE). © 2026 Rami Boubakri.

*Academic engineering project: all seeded events, venues and accounts are fake demo data.*
