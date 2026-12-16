# GAMMAX — E-commerce REST API

REST API for **GAMMAX**, an online shop for gaming PCs, parts and accessories in Cambodia.
Customers browse the catalog, pay with **Bakong KHQR** (confirmed automatically) or **cash on delivery**, and follow their orders by email, Telegram and in-site notifications.
Staff run the whole shop from the admin panel: catalog, orders, money, customers, reports and settings.

![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-14+-4169E1?logo=postgresql&logoColor=white)
![Tests](https://img.shields.io/badge/tests-200%2B-2EA44F)

- **Frontend (React):** [Chana758/EC-GAMAX-Front](https://github.com/Chana758/EC-GAMAX-Front)
- **Deployment guide:** [docs/DEPLOY.md](docs/DEPLOY.md)
- **Live demo:** [ec-gamax.vercel.app](https://ec-gamax.vercel.app) ([API status](https://gammax-api.onrender.com)). The free API server sleeps when nobody uses it, so the first visit can take about a minute.
- **Try it:** on the login page choose *Try as customer* or *Try as staff*. Demo data only, no real payments.

**In short**

- KHQR payments confirmed automatically through the Bakong Open API, with every payment and refund kept as its own record.
- No overselling: stock is taken in a transaction with the rows locked.
- Roles and permissions, an activity log and a sales report for the owner.
- 200+ automated tests.

![GAMMAX storefront](https://raw.githubusercontent.com/Chana758/EC-GAMAX-Front/main/docs/screenshots/storefront-home.jpg)

---

## Contents

- [Features](#features)
- [Tech stack](#tech-stack)
- [Screenshots](#screenshots)
- [How it is built](#how-it-is-built)
- [Getting started](#getting-started)
- [Configuration](#configuration)
- [KHQR payments with Bakong](#khqr-payments-with-bakong)
- [Notifications](#notifications)
- [Background jobs](#background-jobs)
- [API overview](#api-overview)
- [Tests](#tests)
- [Deployment](#deployment)
- [Author](#author)

---

## Features

### For customers
- **Account:** register, log in with a Bearer token (Sanctum), confirm the email address, reset a forgotten password, edit the profile and change the password. Login and register are rate limited.
- **Catalog:** search, category, brand, price, "on sale" and "featured" filters; sort by price, newest, **best selling** (real sales) or **top rated**.
- **Product options:** each variant (colour, RAM, storage…) has its own price, stock and SKU.
- **Reviews** only from customers who received the product, **questions** answered by staff, and **"Notify me"** emails when a sold-out option is back.
- **Checkout priced by the server.** The browser sends item ids and quantities only; prices, delivery and COD fees, and coupons are calculated from the database. If anything changed meanwhile, the API answers `409` with the new total.
- **Delivery** to all 25 provinces, with fees per zone, a free-delivery threshold and an optional map pin.
- **Coupons:** percent or fixed amount, free delivery, minimum order, dates and usage limits.
- **Payment:** dynamic KHQR in USD or riel that confirms by itself, or cash on delivery.
- Order history, order details, cancelling, and a favourites list that follows the customer to other devices.

### For staff and the owner
- **Roles and permissions** (admin, staff, customer) with spatie/laravel-permission and Policies; `/auth/me` returns the permissions so the admin menu shows only what each person may use.
- **Order center:** filters by status, payment, channel and date, search, sorting, "to do" counters (to call, payments to check, refunds, to ship) and owner stats.
- **Money ledger:** every payment and refund is its own row (USD or KHR, exchange rate, reference, who recorded it). Refunds are admin-only.
- **Catalog:** products, variants, gallery images, categories, brands with logos, home page banners with schedules.
- **Customers:** reviews to hide or delete, questions to answer, contact-form inbox, users (block, change role), and the **waiting list** of "Notify me" requests.
- **Sales report:** revenue, orders, average order, items and cancellations compared with the previous period, best sellers and payment methods.
- **Activity log:** who changed prices, stock, orders, payments, coupons or settings, with the old and new values (kept for one year).
- **Shop settings from the admin:** delivery zones and fees, provinces, payment methods, order limits, shop contact details, low-stock level and the shop's promises — no code change needed.

### Built to be safe with real money
- **No overselling:** stock is taken inside a transaction with the variant rows locked (`lockForUpdate`).
- Order lines keep a copy of the name, option, price and image, so old orders never change.
- One bank transaction can pay only one order; money that doesn't match the QR is left for staff to check.
- "Bakong did not answer" is never treated as "not paid", so no order is cancelled by mistake.

---

## Tech stack

| Area | Tools |
|---|---|
| Language and framework | PHP 8.4, Laravel 13 |
| Database | PostgreSQL (SQLite in memory for tests) |
| Auth | Laravel Sanctum (Bearer tokens), signed email-confirmation links |
| Roles | spatie/laravel-permission + Laravel Policies |
| Payments | Bakong Open API (NBC) for KHQR |
| Notifications | Mail (SMTP), database (bell), Telegram Bot API |
| Queue, cache, scheduler | Laravel database queue and cache, Laravel scheduler |
| Tests | PHPUnit feature tests |

---

## Screenshots

The admin panel of the [React frontend](https://github.com/Chana758/EC-GAMAX-Front), which runs on this API (invented demo data):

| Dashboard | Sales report |
|---|---|
| ![Admin dashboard](https://raw.githubusercontent.com/Chana758/EC-GAMAX-Front/main/docs/screenshots/admin-dashboard.jpg) | ![Sales report](https://raw.githubusercontent.com/Chana758/EC-GAMAX-Front/main/docs/screenshots/admin-sales-report.jpg) |

---

## How it is built

```mermaid
flowchart LR
    Shop[React shop and admin] -->|REST, Bearer token| API[Laravel API]
    API --> DB[(PostgreSQL)]
    API --> Queue[Queue worker]
    Cron[Scheduler] --> API
    API -->|Was this QR paid?| Bakong[Bakong Open API]
    Queue --> Mail[Email]
    Queue --> Telegram[Telegram bot]
```

Inside the API, a request goes through:

```
Route (routes/v1)  →  FormRequest (validation)  →  Controller (thin)
       →  Service (business rules, transactions)  →  Model (Eloquent)
       →  API Resource (JSON)
```

```
app/
├── Console/Commands/        # KHQR checks, unpaid orders, Telegram, stock alerts, clean-ups
├── Http/
│   ├── Controllers/Api/V1/  # storefront and customer endpoints
│   ├── Controllers/Admin/V1/# admin endpoints
│   ├── Middleware/          # JSON only, guests only, shared demo accounts
│   ├── Requests/            # validation rules and messages
│   └── Resources/           # JSON responses
├── Models/                  # Product, ProductVariant, Order, Payment, KhqrCode, Review …
├── Notifications/           # order updates, staff alerts, back in stock, email confirmation
├── Observers/               # who hears about an order change
├── Policies/                # who may do what
├── Services/                # OrderService, KhqrPaymentService, BakongClient, StockAlertService …
└── Support/                 # Khqr builder, ShopRules, ShopSettings, ActivityLog
config/shop.php              # default shop settings (zones, fees, payment methods, promises)
config/bakong.php            # Bakong KHQR settings
routes/v1/api_v1.php         # /api/v1/…
routes/v1/admin_v1.php       # /api/v1/admin/…
deploy/                      # nginx, supervisor, crontab, backup and update scripts
docs/DEPLOY.md               # step-by-step server setup
docs/DEPLOY-PORTFOLIO.md     # free demo on Neon, Render and Vercel
```

---

## Getting started

### Requirements
- PHP 8.4+ and Composer
- PostgreSQL 14+
- Node.js 20+ (only for `composer run dev`)

### Install

```bash
git clone https://github.com/Chana758/GAMAX_API.git
cd GAMAX_API
composer install
cp .env.example .env
php artisan key:generate
```

Create a PostgreSQL database (for example `gammax`) and fill in the `DB_*` values in `.env`, then:

```bash
php artisan migrate --seed     # tables, roles, permissions and demo accounts
php artisan storage:link       # public URLs for uploaded images
```

### Run it

The API needs three processes: the web server, the queue worker (emails, Telegram) and the scheduler (KHQR checks, unpaid orders).

```bash
php artisan serve              # http://127.0.0.1:8000/api/v1
php artisan queue:work         # second terminal
php artisan schedule:work      # third terminal
```

After changing `.env` or the code, run `php artisan config:clear` and `php artisan queue:restart` so the worker picks up the change.

### Demo accounts (local only)

| Role | Email | Password |
|---|---|---|
| Admin | the `ADMIN_EMAIL` from `.env` (default `admin@gammax.com`) | `Password123` |
| Staff | `staff@gammax.com` | `Password123` |
| Customer | `customer@gammax.com` | `Password123` |

They come from `AdminUserSeeder`. **Never run the full seeder on a public server**: there, seed only `RolePermissionSeeder` and give the admin a strong password.

---

## Configuration

Everything secret lives in `.env` (never commit it). The main groups:

| Variables | What they are for |
|---|---|
| `APP_URL`, `FRONTEND_URL` | The API's address, and the storefront address used in emails, links and the sitemap |
| `DB_*` | PostgreSQL connection |
| `QUEUE_CONNECTION`, `CACHE_STORE` | `database` works out of the box |
| `MAIL_*` | SMTP for order emails (for Gmail, use an **App Password**) |
| `ADMIN_EMAIL`, `SHOP_CONTACT_*`, `SHOP_FACEBOOK_URL`, `SHOP_TELEGRAM_URL` | Admin account email and the shop's contact details |
| `SHOP_TIMEZONE`, `SHOP_LOW_STOCK_AT` | Cambodia time for reports; when to warn staff about low stock |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_SECRET` | The shop's Telegram bot (polling locally, webhook on the server) |
| `BAKONG_*` | KHQR: API token, receiving account, currencies, QR lifetime, daily request budget |

Delivery fees, provinces, payment methods, order limits, contact details and promises have defaults in `config/shop.php`, and the owner can change all of them later in **Admin → Settings**.

---

## KHQR payments with Bakong

1. The customer chooses KHQR. The API builds a **dynamic KHQR** for the exact amount (USD or riel) with an expiry time, and keeps its MD5.
2. The customer scans it with any Bakong member app (ABA, ACLEDA, Wing…).
3. The order page and the scheduler ask the **Bakong Open API** whether that MD5 was paid. When it was, the payment is recorded with the bank's hash and the order is confirmed: the customer and staff are told at once.
4. If Bakong can't confirm it (no answer, daily limit), the order is **not** cancelled: the customer can tap "I've paid" and staff check it.

Good to know:
- The Bakong API answers only requests from a **Cambodian IP address**, and the token must be renewed about every 90 days. Check everything with `php artisan bakong:check` (and `--order=<number>` after a test payment).
- Requests are counted against a daily budget (`BAKONG_DAILY_LIMIT`). When a token may not use the MD5 list endpoint, QRs are checked one at a time automatically.
- For a bank-account KHQR (for example ACLEDA), set the account number in `BAKONG_ACCOUNT_INFO` and the bank in `BAKONG_ACQUIRING_BANK`, so the money reaches your account.
- Without Bakong settings the storefront can't show a QR: offer only cash on delivery in **Admin → Settings**.

---

## Notifications

| Who | Channels | When |
|---|---|---|
| Customer | Bell in the site, email, Telegram (after linking the bot) | Order placed, payment reminder, confirmed, shipped, delivered, cancelled, question answered |
| Staff and admins | Telegram, bell in the admin | New order, payment received (who paid, amount, reference), payment to check, low stock, new question, contact message |
| Anyone who asked | Email | A sold-out option is back in stock |

---

## Background jobs

Run by `php artisan schedule:work` (or a cron entry on the server, see `deploy/crontab`):

| Command | When | What it does |
|---|---|---|
| `orders:check-khqr` | Every minute | Asks Bakong about KHQR orders whose payment page was closed |
| `orders:remind-unpaid` | Every 15 minutes | One reminder before the payment deadline |
| `orders:cancel-unpaid` | Every 15 minutes | Cancels unpaid orders after the deadline and puts the stock back |
| `stock-alerts:send` | Every 10 minutes | "Back in stock" emails |
| `telegram:poll` | Every minute | Reads bot messages (local polling mode) |
| `images:cleanup-orphans` | Daily 03:00 | Deletes uploaded images nothing uses |
| `model:prune` | Daily 03:30 | Removes activity-log rows older than a year |

By hand: `bakong:check`, `telegram:setup` (webhook on the server), `catalog:fix` (clean product data).

---

## API overview

All endpoints start with `/api/v1`. Protected endpoints need `Authorization: Bearer <token>`.

### Storefront and customers

| Method | Endpoint | Who | Purpose |
|---|---|---|---|
| POST | `/auth/register`, `/auth/login`, `/auth/logout` | Guest / user | Get or revoke a token |
| POST | `/auth/forgot-password`, `/auth/reset-password` | Guest | Password reset by email |
| GET, POST | `/auth/verify-email/{id}/{hash}`, `/auth/email/resend` | User | Email confirmation |
| GET | `/auth/me` | User | Current account, roles and permissions |
| PUT | `/profile`, `/profile/password` | User | Edit profile, change password |
| GET | `/products`, `/products/{slug}`, `/categories`, `/brands`, `/banners`, `/coupons/promo`, `/settings` | Public | Catalog and shop settings |
| GET, POST | `/products/{slug}/reviews`, `/products/{slug}/questions` | Public / customer | Reviews and questions |
| POST | `/products/{slug}/stock-alerts` | Public | "Notify me when it's back" |
| POST | `/contact` | Public | Contact form |
| CRUD | `/addresses` | Customer | Saved delivery addresses |
| POST | `/orders/quote`, `/orders` | Customer | Price the cart, place an order |
| GET | `/orders`, `/orders/{number}` | Customer | Order history and details |
| POST | `/orders/{number}/cancel`, `/orders/{number}/payment` | Customer | Cancel, "I've paid" |
| POST | `/orders/{number}/khqr`, `/orders/{number}/khqr/check` | Customer | Get the KHQR, check the payment |
| GET, POST | `/notifications…` | User | Bell list, unread count, mark as read |
| GET, POST, DELETE | `/telegram`, `/telegram/link` | User | Link or unlink the Telegram bot |
| GET, POST, DELETE | `/favorites`, `/favorites/{product}` | Customer | Favourites |
| GET | `/sitemap.xml` (web route) | Public | Sitemap with storefront links |

### Admin (`/api/v1/admin`, staff and admins)

| Area | Endpoints |
|---|---|
| Dashboard | `GET /dashboard` |
| Catalog | `categories`, `brands`, `products`, `products/{id}/variants`, `variants/{id}`, `uploads/image` |
| Content | `banners` (+ `banners/reorder`), `coupons` |
| Orders | `GET orders`, `orders/summary`, `orders/stats`, `GET/PATCH orders/{number}` |
| Money | `POST orders/{number}/payments`, `POST orders/{number}/refunds` (admin) |
| Customers | `reviews`, `questions`, `contact-messages`, `users`, `stock-alerts` |
| Insights | `reports/sales` (admin), `activity` (admin) |
| Settings | `settings/payments`, `settings/shop` (change: admin) |

---

## Tests

```bash
php artisan test
```

More than 200 tests cover auth, catalog, checkout, coupons, KHQR and Bakong (with a fake Bakong), payments and refunds, notifications, Telegram, reviews, admin pages and settings. They run on SQLite in memory and never touch your database or call real services. One test about PostgreSQL CHECK constraints is skipped on SQLite.

---

## Deployment

A step-by-step guide for an Ubuntu server with Nginx, PHP-FPM, PostgreSQL, Supervisor and cron is in **[docs/DEPLOY.md](docs/DEPLOY.md)**, with ready-made files in [`deploy/`](deploy).
Bakong needs the server to be in Cambodia (a Cambodian IP address).

Free demo for a portfolio (Neon + Render + Vercel): **[docs/DEPLOY-PORTFOLIO.md](docs/DEPLOY-PORTFOLIO.md)**.

---

## Author

**Sam Channa** — ITE student at the Royal University of Phnom Penh

- GitHub: [@Chana758](https://github.com/Chana758)
- Email: csam26176@gmail.com
