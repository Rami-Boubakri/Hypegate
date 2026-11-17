# 🎟️ Hypegate
Secure event ticketing platform built with Symfony 7.4.

## Team
- Rami Boubakri (@Rami-Boubakri): client side & accounts
- Rayen Haouas (@RayenHaouas): admin side & data

## Requirements
Laragon, PHP 8.3.30, MySQL 8.4.3, Composer, Symfony CLI

## Setup
    git clone https://github.com/Rami-Boubakri/hypegate.git && cd hypegate
    composer install
    # create .env.local with DATABASE_URL, MAILER_DSN, APP_SECRET
    php bin/console doctrine:database:create
    php bin/console doctrine:migrations:migrate
    symfony serve -d

## Workflow
Branches: main (stable), develop (integration), feature/<issue>-<name>.
No direct pushes to main/develop. Every PR is reviewed and merged by the other teammate.
