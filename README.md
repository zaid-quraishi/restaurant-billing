# Restaurant Billing

Billing, kitchen and online ordering for one restaurant, by Zaid Quraishi. This is a
single-business edition of a larger product, published as a code sample. The git history starts
where this edition was extracted from that product, so the first commits are large.

- **Till** (`/pos`): dine-in and takeaway bills, split and merge, discounts, GST invoices, UPI QR.
- **Captain** (`/captain`), **kitchen display** (`/kds`) and **floor** (`/floor`): waiters send rounds,
  stations mark them ready, everyone sees the same open bill.
- **Storefront** (`/`): menu, cart, pickup and delivery orders.
- **Owner panel** (`/admin`): menu, stock, staff, reports, CSV export, alerts.
- **Menu import** (`/menu-import`): photo to draft menu, reviewed by the owner before anything is saved.

## Stack

Laravel 13, Filament 5, Livewire, React 19 islands, Tailwind 4, PostgreSQL 16, Docker.

## Worth reading

| Topic | Where |
| --- | --- |
| Settlement, shared table bills, row and advisory locks | `app/Http/Controllers/OrderController.php` |
| A race test for every lock, against a second process | `tests/Feature/ConcurrentWritesTest.php` |
| Bill arithmetic, stock and loyalty, shared by till and storefront | `app/Services/BillWriter.php` |
| Voiding a bill: stock, loyalty and alerts, all or nothing | `app/Services/OrderVoidService.php` |
| Money alerts whose in-app record cannot be switched off | `app/Notifications/NotificationPolicy.php` |
| Public order endpoint: server-side prices and flood caps | `app/Http/Controllers/ShopController.php` |
| Vision model with retry and fallback, result treated as a draft | `app/Services/MenuScanner.php` |
| Push endpoint allowlist against SSRF | `app/Models/PushSubscription.php` |
| CSV export: streaming and formula protection | `app/Services/TransactionExporter.php` |

## Run it

Needs Docker, a POSIX shell and `openssl`.

```sh
(echo "APP_KEY=base64:$(openssl rand -base64 32)"; grep -v '^APP_KEY=' .env.example) > .env
docker compose up -d --build --wait
docker compose exec app php artisan db:seed
```

Open <http://localhost:8052>. The seeder prints one generated password for four logins at
`/login`: `owner@demo.test`, `cashier`, `kitchen` and `waiter`. Set `DEMO_PASSWORD` in `.env` first
to choose it. All demo data is made up, and the seeder refuses to run in production.

To start empty instead of seeding, create the owner and finish setup at `/welcome`:

```sh
docker compose exec app php artisan app:create-owner you@example.test --restaurant="My Restaurant"
```

Nothing leaves your machine by default: mail goes to the log, push is off without keys, and menu
import returns a fixed sample menu. Set `MENU_SCAN_DRIVER=vision` and an API key to use a real model.

## Tests

```sh
docker compose run --rm --build tests
```

The suite runs on PostgreSQL 16, the same engine as production. CI also runs Pint, Biome,
`composer audit`, `npm audit`, browser tests with Playwright, and gitleaks.

## Licence

All rights reserved, published for review only. See [LICENSE](LICENSE) and [CREDITS.md](CREDITS.md).
