<p align="center"><img src="server/public/img/logo.svg" width="80" alt=""></p>

# Print Service

Self-service printing for print shops. Customers scan the shop's QR code, upload PDFs or JPEG/PNG images from their phone, choose colour, sides, copies and pages, and pay at the counter or online with Razorpay. A small app on the shop PC, the **Print Agent**, prints paid documents unattended, reports progress back, and the files are deleted once printed.

```
 customer's phone                                     shop PC
 ┌──────────────┐   upload, pay    ┌──────────────┐   jobs, files    ┌──────────────┐    ┌─────────┐
 │  shop page   │ ───────────────▶ │    server    │ ◀──────────────▶ │ Print Agent  │ ─▶ │ printer │
 │  order page  │ ◀─────────────── │  (Laravel)   │  progress, paid  │   (Tauri)    │    └─────────┘
 └──────────────┘  live progress   └──────┬───────┘                  └──────────────┘
                                          │
                     Pusher (live updates) · MinIO / S3 (files) · Razorpay (payments)
```

## Repository

| Path | What it is |
| --- | --- |
| `server/` | Laravel 13 app: customer shop and order pages, admin portal, the agent API, Razorpay payments. |
| `client/` | The Print Agent: a Tauri 2 desktop app (Rust core, plain HTML/JS window) for the shop PC. |
| `.github/workflows/` | `server.yml` tests the server and publishes its Docker images; `client.yml` builds the Windows and macOS installers and publishes releases. |

## Server: local development

Requires Docker. The app runs on [Laravel Sail](https://laravel.com/docs/sail) with Postgres, Valkey and Mailpit.

```bash
cd server
cp .env.example .env
```

Set `ADMIN_EMAIL` and `ADMIN_PASSWORD` in `.env` (the first admin), and the storage and payment settings you need (see [Configuration](#configuration)). Then install the PHP packages:

```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/var/www/html" -w /var/www/html \
    laravelsail/php84-composer:latest composer install --ignore-platform-reqs
```

Start the containers and set up the database:

```bash
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate --seed
./vendor/bin/sail npm install
./vendor/bin/sail npm run dev
```

In two more terminals, run the queue worker and the scheduler:

```bash
./vendor/bin/sail artisan queue:work --queue=realtime,default
```

```bash
./vendor/bin/sail artisan schedule:work
```

The app is at http://localhost:8080 (sign in with `ADMIN_EMAIL`), and Mailpit, for password-reset mails, at http://localhost:8025.

### Configuration

All settings live in `server/.env`; `.env.example` lists them with development defaults.

| Setting | Purpose |
| --- | --- |
| `APP_URL` | Public address of the server. Shop links, QR posters and the Print Agent use it. |
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | The super admin created or updated by `db:seed`. |
| `PRINT_DISK`, `MINIO_*` | Where customer files are kept until printed. `minio` is any S3-compatible store; `local` keeps them on the server's disk. |
| `BROADCAST_CONNECTION`, `PUSHER_*` | `pusher` with your Pusher keys pushes updates instantly. With `log`, order pages and shop PCs check every 30 seconds instead. |
| `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET` | Online payment. In the Razorpay dashboard, add a webhook to `https://<your domain>/api/razorpay/webhook` for the event `order.paid`. Test keys start with `rzp_test_`. |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | Optional "Login with Google" for admins. The redirect URL is `/oauth/google/callback`. |
| `GOOGLE_DOMAIN` | Limits Google sign-in to one Google Workspace domain. Empty: any verified Google account. Either way, only users an admin has created can sign in. |
| `PRINT_MIN_CLIENT_VERSION` | Print Agents older than this are told to update. |

Orders nobody pays for are cancelled after 24 hours by the scheduler. Each order takes up to 20 files of up to 100 MB.

### Admin portal

- **Shops:** one per shop PC. Set prices, free printing, payment (pay at counter, pay online, or customer chooses) and auto-paid. **Make code** gives a 6-digit code, valid for 30 minutes, to pair the shop PC. **Poster** prints the shop's QR code.
- **Orders:** every order with its payment; cancel from here.
- **Users** and **Roles:** who can sign in and what they can do.

## Print Agent (`client/`)

Requires Node 22, Rust (stable) and the [Tauri prerequisites](https://v2.tauri.app/start/prerequisites/) for your system.

```bash
cd client
npm install
npm run tauri:sim
```

`tauri:sim` runs the agent against the local server with simulated printing: a stand-in `lp` keeps the PDFs in a temp folder, so nothing reaches a real printer. Use `npm run tauri dev` to print for real.

On first start the agent asks for a pairing code: use **Make code** on the shop in the admin portal. Paired, it shows the shop's orders, lets staff mark counter payments, and prints paid documents on the printers enabled for the shop.

- **Printing:** on Windows the agent uses SumatraPDF, bundled in the installer; on macOS and Linux it uses CUPS (`lp`).
- **Server address:** read from `settings.json` in the app's data folder, created on first start with `https://print.sidharth.xyz`. The gear on the pairing screen opens that folder. Change `serverUrl`, then quit the agent from the tray and start it again. A sign-in only works with the server that issued it, so changing the address means pairing again.

  | System | Folder |
  | --- | --- |
  | Windows | `%APPDATA%\xyz.sidharth.print` |
  | macOS | `~/Library/Application Support/xyz.sidharth.print` |
  | Linux | `~/.local/share/xyz.sidharth.print` |

- **Development variables:** `PSVC_SERVER_URL` overrides the settings file, `PSVC_MONITOR=off` turns off print progress tracking, and `PSVC_MONITOR_SIM=1` simulates it.
- **Installers:** the `client.yml` workflow builds a Windows installer and a universal macOS `.dmg`. To release, set the version in `client/src-tauri/tauri.conf.json`, `client/src-tauri/Cargo.toml` and `client/package.json`, then push a matching tag such as `v0.1.1`: the workflow builds both installers and publishes them on a GitHub release. Pull requests that change `client/`, and manual runs from the Actions tab, build them too, as the artifacts `print-agent-windows` and `print-agent-macos`. Neither is code-signed, so Windows SmartScreen and macOS Gatekeeper warn on first start.

## Tests

```bash
cd server && ./vendor/bin/sail artisan test && ./vendor/bin/sail pint --test
```

```bash
cd client/src-tauri && cargo test
```

The `server.yml` workflow runs the server tests and Pint on pushes to `main` and on pull requests that change `server/`.

## Deployment

On `main`, the `server.yml` workflow publishes two images to GitHub Packages, tagged `latest` and with the commit sha:

- `ghcr.io/<owner>/<repo>/server-app`: PHP-FPM with the code. The same image runs the queue worker, the scheduler and migrations.
- `ghcr.io/<owner>/<repo>/server-web`: nginx in front of it.

On the server, put `server/compose.prod.yaml` next to a filled-in `.env`, with `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL=https://<your domain>`, and run:

```bash
docker login ghcr.io
export SERVER_IMAGE=ghcr.io/<owner>/<repo>/server
docker compose -f compose.prod.yaml pull
docker compose -f compose.prod.yaml up -d
docker compose -f compose.prod.yaml run --rm app php artisan db:seed --force
```

Migrations run first, then the app, queue (`realtime,default`), scheduler and web containers start. The last command creates the first admin from `ADMIN_EMAIL` and `ADMIN_PASSWORD`. nginx listens on `WEB_PORT` (default 8080); put TLS in front of it. To roll back, set `TAG` to an earlier commit sha.

Postgres, Valkey, the file store, Pusher and Razorpay run outside this stack; point `.env` at them.

To build the images locally:

```bash
cd server
docker build --target app -t print-server-app .
docker build --target web -t print-server-web .
```

## License

[GNU Affero General Public License v3.0](LICENSE). If you run a modified version of the server for others over a network, you must offer them its source code.

The Windows installer bundles [SumatraPDF](https://www.sumatrapdfreader.org/), which is licensed under GPLv3.
