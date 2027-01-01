<div align="center">

<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/logo-dark.svg">
    <img src="docs/logo-light.svg" width="300" alt="Laterly">
  </picture>
</h1>

**Write a letter today. It arrives by email on the date you choose, up to 10 years from now.**

Self-hosted, with no accounts and no passwords.

Live in Turkish at **[laterly.tr](https://laterly.tr)**

[![Site: laterly.tr](https://img.shields.io/badge/site-laterly.tr-a3123f)](https://laterly.tr)
[![CI](https://github.com/itsbykus/laterly/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/itsbykus/laterly/actions/workflows/ci.yml)
[![License: AGPL-3.0](https://img.shields.io/badge/license-AGPL--3.0-14234b)](LICENSE)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-14234b)
![Storage: SQLite](https://img.shields.io/badge/storage-SQLite-14234b)
![Package dependencies: 0](https://img.shields.io/badge/package_dependencies-0-14234b)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/home-dark.png">
  <img src="docs/home-light.png" width="820" alt="The home page: a headline next to a letter rising out of an open envelope, postmarked 1 January 2037">
</picture>

[Quick start](#quick-start) · [How it works](#how-it-works) · [Security](#security-and-privacy) · [Configuration](#configuration) · [Deploy on Coolify](#deploy-on-coolify) · [Backups](#backups)

</div>

> [!NOTE]
> The interface, emails and error messages are in Turkish. Code and documentation are in English.

## Features

- Write up to 20,000 characters, from a blank page or one of seven templates, and pick any date from tomorrow to 10 years ahead. On the home page, each template is a postage stamp that opens the form.
- Send the letter to yourself or to someone else. Recipients get an ordinary email and never need an account.
- Seal the letter with a 6-digit code sent to your email address. The same kind of code signs you in later.
- See your waiting letters, change a delivery date, cancel a letter, or move everything to a new email address.
- Failed deliveries are retried four times over about four days. If the server was down on the delivery date, the letter goes out once it is back.
- Once a year, writers are asked whether the addresses on their waiting letters are still in use.
- Every delivered letter has a link that stops all further letters from the site to that recipient.
- The page works with a keyboard and announces errors to screen readers. It has light and dark themes and fits screens down to 360 pixels wide.

<p align="center">
  <img src="docs/stamps.png" width="49%" alt="Eight postage stamps, one for each letter template">
  <img src="docs/write.png" width="49%" alt="The writing page: a letter on ruled paper next to the delivery settings">
</p>

<div align="center">
<table>
  <tr>
    <td><img src="docs/code.png" width="240" alt="Phone screen asking for the 6-digit code"></td>
    <td><img src="docs/sealed.png" width="240" alt="Phone screen confirming the sealed letter with its delivery date and Capsule ID"></td>
    <td><img src="docs/my-letters.png" width="240" alt="Phone screen listing three waiting letters with buttons to change the date or cancel"></td>
  </tr>
  <tr>
    <td align="center">Enter the code</td>
    <td align="center">The letter is sealed</td>
    <td align="center">Manage it later</td>
  </tr>
</table>
</div>

## Quick start

You need Docker.

```sh
git clone https://github.com/itsbykus/laterly.git
cd laterly
cp .env.example .env
openssl rand -base64 32   # put in .env as ENCRYPTION_KEYS=k1:<output>
openssl rand -base64 32   # put in .env as HMAC_KEY=<output>
docker compose up --build
```

The two keys must be different. If you don't have `openssl`, generate a key with:

```sh
docker run --rm php:8.5-apache php -r 'echo base64_encode(random_bytes(32)), "\n";'
```

Open http://localhost:8080. No email leaves your machine in local mode; codes and letters are written to files instead. To read the latest one:

```sh
docker compose exec app sh -c 'cat "$(ls -t /data/dev-mail/*.txt | head -1)"'
```

## How it works

```mermaid
sequenceDiagram
    actor W as Writer
    participant L as Laterly
    actor R as Recipient
    W->>L: Letter, date and addresses
    L->>L: Encrypt and store as pending
    L-->>W: Email with a 6-digit code
    W->>L: Enter the code
    L-->>W: Email with Capsule ID and date
    Note over L: Waits until the delivery date
    L->>L: Decrypt after 09:00 Istanbul time
    L-->>R: Email with the full letter
```

Dashed arrows are emails, which go out through the mail service.

A letter moves through these states:

```mermaid
stateDiagram-v2
    direction TB
    [*] --> pending: written
    pending --> sealed: correct code
    sealed --> sending: delivery date
    sending --> sealed: retry
    sending --> sent: accepted
    sending --> failed: gave up
    failed --> sealed: new date
```

“Accepted” refers to the mail service. A letter fails after five errors, or at once if the recipient has blocked letters from the site. Cancelling a sealed letter deletes it immediately; other deletions are listed under [Retention](#retention).

Retries wait 1, 6, 24 and 72 hours. When a letter fails for good, the writer is told and has 30 days to choose a new date.

### Project layout

```text
public/       Web root: page, styles, script, logo, fonts and the single API entry point (api.php)
src/          Configuration, database, encryption, codes, letters, delivery
bin/          Scheduled tasks and backup tools
templates/    Email texts and the page for blocking letters
docker/       Apache configuration and entrypoint
tests/        Application tests, container checks, secret scan
```

There is no framework, Composer package, npm, build step or CDN. Fonts are served from the site itself, and it has no analytics or tracking code. All persistent data lives under `/data`.

## Security and privacy

| Area | What Laterly does |
|---|---|
| Letter text | Stored encrypted with XChaCha20-Poly1305, using a new nonce per letter. The ciphertext is bound to its record and cannot be decrypted if moved to another one |
| Codes | Valid for 10 minutes, single use, at most 5 attempts. Only a keyed hash is stored |
| Sessions | `HttpOnly`, `Secure`, `SameSite=Strict` cookie that expires after 30 idle minutes |
| Requests | `Origin` check, JSON-only `POST`, prepared SQL statements |
| Browser | A CSP that forbids inline scripts and styles, plus `nosniff`, `no-referrer` and a framing ban |
| Abuse limits | Codes per address and per IP, letters per sender and per recipient |
| Account discovery | A sign-in request gets the same response whether or not the address has letters |
| Capsule ID | A tracking number only. It gives no access to anything by itself |

To report a vulnerability, see [SECURITY.md](SECURITY.md).

### Limits you should know about

> [!WARNING]
> **If you lose the encryption key, the letters cannot be recovered.** Keep the key somewhere other than the database backups.

- Encryption is not end to end. The server decrypts each letter to deliver it, so anyone with access to both the server and the key can read the letters.
- The full text of a letter passes through the mail service on delivery, and Brevo measures opens and clicks in the emails it sends.
- “Sent” means the mail service accepted the message. It does not confirm that the letter reached an inbox.
- Laterly runs on one server. `/data` must be on a local disk; network disks such as NFS are not supported.
- Someone who loses access to the address they wrote from can no longer manage those letters. There is no other way in.
- The domain, the mail account and the server must still be working on the delivery date.

### Retention

| Record | Kept for |
|---|---|
| Letter never confirmed with a code | 48 hours |
| Sealed letter | Until delivered or cancelled |
| Sent or failed letter | 30 days |
| Rate limit records | 48 hours |
| Recipient blocks and hashes of block links | Indefinitely |
| Backups | The latest 14 |

A daily maintenance task removes expired records.

## Configuration

All settings are environment variables. They come from `.env` locally and from Coolify in production.

| Variable | Description |
|---|---|
| `APP_ENV` | `production` or `local` |
| `APP_NAME`, `APP_URL` | Name used in emails and the page title, and the site address. `APP_URL` must match the address in the browser exactly, without a trailing `/` |
| `SOURCE_URL` | Source code link in the page footer. Under the AGPL it should point to the source of the version you run |
| `CONTROLLER_NAME`, `CONTROLLER_EMAIL` | Data controller named in the privacy notice |
| `MAIL_DRIVER` | `log` (local only) or `http` (Brevo) |
| `MAIL_FROM`, `MAIL_API_KEY` | Sender address and Brevo API key |
| `ENCRYPTION_KEYS`, `ACTIVE_KEY_ID` | List of `id:base64` keys, and the id used for new letters |
| `HMAC_KEY` | Key for hashing codes, sessions and addresses |
| `TRUSTED_PROXIES` | Network of the reverse proxy, e.g. `10.0.1.0/24`. If it is wrong, the per-IP limit treats all visitors as one |

Production needs every variable in this table. If one is missing, `/data` is not mounted or the keys don't match the database, the container prints the reason and stops.

<details>
<summary><strong>Optional settings</strong></summary>

| Variable | Default | Description |
|---|---|---|
| `HEARTBEAT_URL` | none | Called after every `send.php` run that had no errors |
| `BACKUP_KEEP` | 14 | Number of backups to keep |
| `RATE_CODE_COOLDOWN_SECONDS` | 60 | Wait between two codes to the same address |
| `RATE_CODES_PER_EMAIL_HOUR` | 5 | Codes per address per hour |
| `RATE_CODES_PER_IP_HOUR` | 20 | Codes per IP per hour |
| `RATE_SEALS_PER_SENDER_DAY` | 5 | Letters per sender per day |
| `RATE_SEALS_PER_RECIPIENT_DAY` | 3 | Letters per recipient per day, including letters to yourself |

</details>

<details>
<summary><strong>Rotating the encryption key</strong></summary>

Add the new key without removing the old one, then switch the active id: `ENCRYPTION_KEYS=k1:...,k2:...` and `ACTIVE_KEY_ID=k2`. Keep `k1` in the list until the last letter written with it has been deleted, which can take more than 10 years.

`HMAC_KEY` cannot be changed.

</details>

## Email

The `http` driver is written for [Brevo](https://developers.brevo.com/reference/send-transac-email). To use another service, change the `HttpMailer` class in `src/mail.php` and the privacy notice in `public/index.html`.

1. Add your sending domain in Brevo and create the DNS records it gives you: a verification code (TXT), two **DKIM** records (CNAME) and a **DMARC** record (TXT).
2. Create an API key and set it as `MAIL_API_KEY`. If your Brevo account only accepts authorized IP addresses, add your server's address.
3. Turn on anonymous tracking for transactional emails in Brevo's settings. Brevo adds an open pixel and tracked links to every email; most plans can make these anonymous but not remove them.
4. Check the daily limit of your plan, because many letters can fall on the same day, such as New Year's Day. Sealing a letter takes two emails and delivering it takes one. An email rejected over the limit counts as a failed attempt, and a letter is marked `failed` after the fifth.
5. Send a code to your own address before you open the site to others.

If the connection drops after Brevo has accepted a letter, the retry an hour later can deliver it a second time. Laterly prefers a rare duplicate to a lost letter.

## Deploy on Coolify

1. **Source:** connect the repository through a GitHub App, then choose the `main` branch and the **Dockerfile** build pack. `compose.yaml` is for local development only.
2. **Network:** set **Ports Exposes** to `8080` and enter the domain with `https://`. Don't publish a port on the host, since that turns off rolling updates.
3. **Storage, before the first deploy:** go to **Persistent Storage > Add > Volume Mount** and add a named volume with **Destination Path** `/data`. The container refuses to start without it.
4. **Environment variables:** enter the variables from [Configuration](#configuration) and set **Build time** to **Not available during build** for all of them. For `TRUSTED_PROXIES`, use the `Subnet` shown by `docker network inspect coolify` on the server. If the domain also sits behind a second proxy such as Cloudflare, the per-IP limit counts that proxy instead of the visitor, so use “DNS only”.
5. **Health check:** leave Coolify's own **Healthcheck** disabled. Enabling it overrides the `HEALTHCHECK` in the image.
6. **Scheduled tasks:** add these under **Scheduled Tasks**. Times follow the server's time zone; `send.php` itself checks for 09:00 in Istanbul.

   | Task | Command | Frequency | Timeout |
   |---|---|---|---|
   | Delivery | `php /app/bin/send.php` | `7 * * * *` | 300 |
   | Maintenance | `php /app/bin/maintain.php` | `23 3 * * *` | 300 |
   | Backup | `php /app/bin/backup.php` | `41 2 * * *` | 300 |

7. **Notifications:** turn on notifications for failed tasks. Monitoring from outside with `HEARTBEAT_URL` also catches a task that has stopped running.
8. **Automatic deploys:** set **Advanced > Deployment > Auto deploy** to **Deploy on push (webhooks)**. Coolify does not wait for CI, so set up [branch protection](#running-your-own-fork) first.
9. **Preview deployments:** keep them off. The repository is public, and a stranger's pull request could run code on your server.
10. **Off-site backups:** follow [Backups](#backups) and test a restore once.
11. **Rolling back:** use **Rollback** to return to an earlier image. It does not touch the database, and it doesn't need to: each migration stays compatible with the previous version.

> [!IMPORTANT]
> Coolify disables a task after 10 failures in a row if the first of them is more than 24 hours old. A disabled delivery task sends no letters. After fixing the cause, check the task and press **Enable** if needed.

### Before you go live

The privacy notice on the site is a **draft** written for Turkish data protection law (KVKK) and still contains `[DOLDUR]` (“fill in”) fields. Complete them and have a lawyer review the text. Update it whenever retention periods or the mail service change.

## Backups

`backup.php` writes a consistent copy of the live database to `/data/backups/app-<timestamp>.sqlite` and keeps the latest 14. A backup is also taken before each migration.

- **Copy the backups to a private location off the server.** A backup on the same disk as the volume is lost with that disk.
- Copy only the `backups/` folder. A copy of the live `app.sqlite` may be corrupt or miss recent changes.
- **Store the encryption key separately.** Anyone holding both can read the letters, and without the key no backup can be decrypted.
- Deleted letters remain in backups until those backups expire. Set an expiry for your off-site copies too.

To check that a backup opens and every letter in it decrypts, run this in the container. Without an argument it uses the latest backup:

```sh
php /app/bin/restore-check.php
php /app/bin/restore-check.php /data/backups/app-20300101-024100.sqlite
```

<details>
<summary><strong>Restoring a backup</strong></summary>

Everything after the backup is lost: newer letters disappear, cancelled letters come back, and letters delivered in the meantime are sent again.

1. Stop the application in Coolify.
2. Swap the files on the server. Leftover `-wal` and `-shm` files would corrupt the restored database, so they are moved as well.

   ```sh
   docker run --rm --user www-data -v VOLUME_NAME:/data php:8.5-apache sh -c '
     cd /data &&
     mkdir -p old && mv app.sqlite* old/ &&
     cp backups/app-TIMESTAMP.sqlite app.sqlite'
   ```

3. Start the application with the same keys and check that a letter shows up in the list.
4. Delete `/data/old` once everything works.

</details>

## Development

```sh
docker compose exec app php tests/run.php   # application tests
bash tests/docker.sh                        # image, persistence and concurrency checks
bash tests/secrets.sh                       # secret scan, run before every commit and push
```

With PHP 8.4 or later installed, `php tests/run.php` also works without Docker.

CI builds the image and runs all three scripts on every pull request. Contribution rules are in [CONTRIBUTING.md](CONTRIBUTING.md).

### Running your own fork

Coolify deploys whatever reaches `main`. In your fork, open **Settings > Rules > Rulesets** and protect `main`:

- require a pull request before merging
- require the `test` check to pass
- block force pushes and branch deletion

Under **Settings > Advanced Security**, also enable private vulnerability reporting and secret scanning. If a secret is ever pushed, deleting it is not enough; replace the key.

## License

[AGPL-3.0](LICENSE). You may use, change and host Laterly yourself. If you offer a modified version as a service, you must make its source code available to its users.

The Besley, Archivo and Archivo Narrow fonts in `public/fonts/` are under the SIL Open Font License; each license file is next to its font.
