# Installation

## Requirements

- PHP 8.4.1 or newer (as Symfony 8 needs) with the extensions `ctype`, `iconv`, `pdo_mysql` and
  `sodium`, and [Composer](https://getcomposer.org)
- MariaDB 10.11 or newer, or MySQL 8.4 or newer (older ones are past their
  end of life, and Doctrine drops them with DBAL 5)
- a web server with `public/` as document root
- a cron job (or another way to run a command every minute) for the
  scheduled syncs and security mails
- outgoing HTTPS to the [data sources](data-sources.md), to GitHub for the
  Sass binary on the first build, and an SMTP server (or any other
  [Symfony Mailer transport](https://symfony.com/doc/current/mailer.html#using-built-in-transports))

Node.js and npm aren't needed: the first build downloads the standalone Dart
Sass binary to `var/sass/`, and the JavaScript packages come through the
importmap. A server without access to GitHub can use an installed Dart Sass
instead, set via `binary` in `config/packages/symfonycasts_sass.yaml`, or
[build elsewhere](#building-elsewhere).

## Setup

Install a released version, never `main` (the latest version is on the
[releases page](https://github.com/portrino/cms-observer/releases)):

```bash
git clone --branch <version> https://github.com/portrino/cms-observer.git
cd cms-observer
bin/setup
```

`bin/setup` installs the dependencies and, on the first run, asks for the
settings, checks them and writes `.env.local`:

| Setting | Variable | Notes |
|---|---|---|
| Public URL of the Observer | `DEFAULT_URI` | used for the links in the mails and as the only host the [MCP server](mcp.md) answers for |
| Database URL | `DATABASE_URL` | e.g. `mysql://user:pass@127.0.0.1:3306/observer`; the server version is detected and added, the database is created if it doesn't exist |
| Mailer DSN | `MAILER_DSN` | e.g. `smtp://user:pass@smtp.example.com:587` |
| Sender address | `MAILER_FROM_ADDRESS` | defaults to `no-reply@<host of the URL>` |
| Timezone | `APP_TIMEZONE` | e.g. `Europe/Berlin`, defaults to PHP's; used by the web server and the scheduler's worker alike, whose `php.ini` often differ |
| Wordfence API key | `WORDFENCE_API_KEY` | optional, free key from wordfence.com → Account → Integrations; without it WordPress plugins aren't checked for vulnerabilities |
| GitHub token | `GITHUB_API_TOKEN` | optional; a token without any permissions (fine-grained: "Public repositories (read-only)", no permissions). Reads the commits between versions of TYPO3 packages on GitHub for breaking changes (ADR-0007); GitLab and Codeberg need no token. Without it, packages on GitHub rely on the TER comments |
| Packagist contact | `PACKAGIST_CONTACT_EMAIL` | optional; sent in the User-Agent of every Packagist API request, as Packagist asks API users for a contact address |
| (generated) | `APP_SECRET`, `TOTP_ENCRYPTION_KEY` | back up `TOTP_ENCRYPTION_KEY`: without it every two-factor login has to be reset. `app:upgrade` stops if `APP_SECRET` is empty: it is Symfony's `kernel.secret` |

Then it creates the database schema, builds the assets, asks for the first
login and prints the cron job to add:

```
* * * * * /usr/bin/php /path/to/cms-observer/bin/console messenger:consume scheduler_default --time-limit=55 --memory-limit=128M
```

`.env.local` is readable by its group only; the web server's user needs to
be its owner or in its group.

### Without interaction

For scripts or provisioning, pass the settings as options:

```bash
bin/setup --no-interaction \
  --observer-url=https://observer.example.com \
  --database-url=mysql://user:pass@127.0.0.1:3306/observer \
  --mailer-dsn=smtp://user:pass@smtp.example.com:587
php bin/console app:user:create <email> <name>   # asks for the password
```

To try a local installation without sites of your own,
`php bin/console app:demo:seed --sync` adds demo projects and rates them
(only on an Observer without projects); `--offline` rates them from a fixed
snapshot instead, without any request.

If the settings come from real environment variables (e.g. in a container)
instead of `.env.local`, `bin/setup` skips the questions and only updates;
`bin/setup --setup` forces them.

## Logs

Errors of the web server and of the scheduler's worker go to
`var/log/prod-YYYY-MM-DD.log`, deprecations to
`var/log/prod.deprecations-YYYY-MM-DD.log`; both keep the last 14 days. The
web server and the cron job must be able to write to `var/log`, e.g. run as
the same user.

## Updating

Read the release notes of the new version first, and back up the database:
migrations can't always be undone.

```bash
git fetch --tags
git checkout <version>
bin/setup
```

With an existing `.env.local`, `bin/setup` only updates: dependencies,
database migrations, assets and cache. The report API stays compatible with
older clients, so the Observer can be updated before the clients.

## Staging

A staging Observer is installed like production, with `bin/setup` on its own
checkout (it runs with `APP_ENV=prod` outside DDEV). Differences:

- Its own database and URL; never share the production database.
- It sends the same security mails. To keep them from customers and project
  managers, use a mail catcher (e.g. Mailpit) as the Mailer DSN, or
  `null://null` to send none.
- It only gets the reports of sites whose client points to its URL with one
  of its tokens. Without such sites, `php bin/console app:demo:seed` adds
  demo projects.
- With a copy of the production database, also copy `TOTP_ENCRYPTION_KEY`
  from the production `.env.local`, otherwise every two-factor login has to
  be reset. A later `bin/setup --setup` keeps it.
- It syncs with Packagist, GitHub and Wordfence too; a GitHub token of its
  own keeps the two instances from sharing a rate limit.

## Building elsewhere

`bin/setup` builds on the server. To build on a CI or build server instead,
run there

```bash
APP_ENV=prod composer install --no-dev --optimize-autoloader
APP_ENV=prod php bin/console importmap:install
APP_ENV=prod php bin/console sass:build
APP_ENV=prod php bin/console asset-map:compile
```

and on the server, after copying the result, `php bin/console app:upgrade --skip-assets`.
