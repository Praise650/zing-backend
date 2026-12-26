# Zing Backend

Laravel 13 API for the Zing study companion app. Project rules and status: `START.md`, `CLAUDE.md` and `z-context-docs/`.

API conventions: `docs/api.md`.

## Requirements

- PHP 8.4.1 or later, with `pdo_pgsql` (and `pdo_sqlite` for tests)
- Composer 2
- PostgreSQL

## Setup

1. Create the database role and database (once):

   ```sh
   sudo -u postgres createuser --pwprompt zing
   sudo -u postgres createdb --owner=zing zing
   ```

2. Install and configure:

   ```sh
   composer install
   cp .env.example .env        # skip if .env already exists
   php artisan key:generate    # only for a new .env
   ```

3. Set `DB_PASSWORD` in `.env`, then migrate and run:

   ```sh
   php artisan migrate
   php artisan serve
   ```

Emails go to `storage/logs/laravel.log` locally (`MAIL_MAILER=log`). Emailed links use `APP_URL`. Expired tokens are cleared by the scheduler (`php artisan schedule:work` locally, cron in production).

## AI generation

Set `HF_TOKEN` in `.env` (a Hugging Face token allowed to call Inference Providers). Generation also needs a queue worker:

```sh
php artisan queue:work
```

Restart the worker after changing code or `.env`. The model, provider, prices and limits are in `config/ai.php`; change prices together with the model or provider.

## Checks

```sh
composer test                # Pest (in-memory SQLite)
vendor/bin/pint --test       # code style
composer audit               # dependency advisories
```
