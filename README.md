<p align="center">
  <a href="https://onsightor.com"><img src="https://onsightor.com/assets/favicon.svg" width="64" height="64" alt="Onsightor"></a>
</p>

<h1 align="center">Onsightor</h1>

<p align="center"><strong>Your analytics, right on your own server.</strong><br>
See who visits, where they come from, and what they do on every page.</p>

<p align="center">
  <a href="https://onsightor.com/download">Download</a> ·
  <a href="https://onsightor.com/demo/">Live demo</a> ·
  <a href="https://onsightor.com/docs">Install guides</a> ·
  <a href="https://onsightor.com/faq">FAQ</a> ·
  <a href="https://onsightor.com/compare">Compare</a>
</p>

<p align="center">
  <img alt="Licence: AGPL-3.0" src="https://img.shields.io/badge/licence-AGPL--3.0-2E3AC2">
  <img alt="PHP 8.2+" src="https://img.shields.io/badge/PHP-8.2%2B-1C1B3A">
  <img alt="Database: SQLite" src="https://img.shields.io/badge/database-SQLite-1C1B3A">
  <img alt="No cookies" src="https://img.shields.io/badge/cookies-none-F5C518">
</p>

![The Onsightor overview: visitors, pageviews, visits, bounce rate and time per visit above a chart](https://onsightor.com/assets/img/overview.webp)

Onsightor is website analytics you install on your own hosting. It's one PHP app and one SQLite file: no database server, no Node, no Docker. It runs on ordinary shared hosting as well as on a VPS. Your visitors' data stays on your server.

## Features

The free version is free forever: up to 5 websites, one account, and no limit on visits or history.

- **Overview:** visitors, pageviews, visits, bounce rate and time per visit, compared with the period before.
- **Live view:** who is on your sites right now and what they're reading.
- **Visits log:** every visit step by step, with pages in order, time on each, country, device and source.
- **Returning visitors:** earlier visits folded into one profile, without cookies.
- **Sources by exact site:** search engines, social networks, referring sites, campaigns and email. ChatGPT, Perplexity, Gemini, Copilot and Claude count as their own channel.
- **Pages:** top, landing and exit pages, titles, scroll depth and time on page.
- **Events and goals:** outbound links and downloads tracked automatically, 404 pages, custom events, and goals with conversion rates.
- **Places and devices:** countries, cities, a world map, devices, browsers, systems and screen sizes.
- **Filters and notes:** click any row to filter every report; mark launches on the chart.
- **Tracking from your own domain:** use a one-file relay, a few nginx lines or the WordPress plugin. Pages never mention your dashboard, and ad blockers rarely block it.
- **Secure by default:** two-factor sign-in, a lockout after failed attempts, sessions renewed daily, and private folders checked by the installer.
- **One-click updates:** a bell when a new version is out, signed packages, database and files backed up first, one-click rollback.

Coming as an optional premium add-on: session recordings, Google Search Console keywords, more websites and more accounts.

## Requirements

- PHP 8.2 or newer with `pdo_sqlite` (SQLite 3.35+) and `mbstring`; `intl` is optional (country names)
- HTTPS
- A cron job, recommended (hourly)

## Install

1. [Download the latest release](https://onsightor.com/download) (or clone this repository) and unzip it. You get a folder named `onsightor`; rename it if you like, for example `stats`.
2. Upload it to your site (`example.com/stats`), or to its own subdomain with the document root set to its `public` folder.
3. On nginx, add the rules from `deploy/nginx-cloudpanel.conf` so the private folders can't be downloaded. Apache and LiteSpeed use the included `.htaccess` files.
4. Open `https://example.com/stats/`. The installer checks your server, makes sure the private folders really can't be downloaded, and creates your account.

Then add your website and paste the tracking line into the `<head>` of your pages:

```html
<script defer src="https://example.com/stats/public/s.js" data-site="YOUR_SITE_ID" data-api="https://example.com/stats/public/c.php"></script>
```

Step-by-step guides for cPanel, hPanel, Plesk, DirectAdmin, CloudPanel, a VPS and Cloudflare: **[onsightor.com/docs](https://onsightor.com/docs)**. WordPress users can install the free Onsightor Analytics plugin instead of pasting the line.

## Privacy

- No cookies. Returning visitors are recognised with one random ID kept in the visited site's own browser storage, and you can switch that off.
- IP addresses are used only for the country lookup and bot filtering, and are never stored.
- Visitor data never leaves your server.
- Once a week each install sends onsightor.com a short report. It contains a random install ID, the version and edition, the dashboard's domain, the number of websites, which premium features are on, and the licence key if any. It never contains visitor data. Settings shows exactly what is sent.

## Updating

When a new version is out, a bell appears in your dashboard: click **Update now**. The signed package is downloaded from onsightor.com and checked, your database and the files it changes are backed up, and you can roll back in one click. The daily check sends only the installed version number and can be turned off in **Manage → Settings**.

Without internet access on the server, download the release from [onsightor.com/download](https://onsightor.com/download) and upload it under **Manage → Updates**.

- Every package is signed (Ed25519), and your install refuses any package that isn't.
- Every file is checked against its checksum.
- A backup is taken first, and you can roll back in one click.

## Project layout

```
app/        PHP code (no framework, no Composer dependencies)
public/     the only folder served to the web: dashboard, tracker (s.js, source in s.src.js), collector
config/     settings, written by the installer
database/   the SQLite database and the optional GeoIP file
storage/    backups, logs, sessions
cron/       cron.php, the hourly job
deploy/     nginx rules
```

## Contributing

**No support is offered.** The [install guides](https://onsightor.com/docs) and [FAQ](https://onsightor.com/faq) are the only help: issues asking for install or how-to help are closed. Bug reports, fixes and guide improvements are welcome; see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security problems privately as described in [SECURITY.md](SECURITY.md), not in a public issue.

## Licence

Onsightor's free edition is released under the [GNU Affero General Public License v3](LICENSE).

- You can use it on any website, including commercial ones, and change it.
- If you let others use a changed version over a network, share your changes under the same licence.

Bundled: Readex Pro font (SIL Open Font License) and country-flag-icons (MIT). Also included: the IP to Country Lite database by [DB-IP](https://db-ip.com) (CC BY 4.0) in `database/geo/`, so countries work straight after install. Settings → GeoIP can refresh it every month.

**Name and logo:** the licence covers the code, not the name. Onsightor™ and its logo are trademarks: a fork or a paid service built on Onsightor needs its own name and logo. See the [trademark policy](https://onsightor.com/trademark).
