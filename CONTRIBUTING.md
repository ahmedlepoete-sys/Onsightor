# Contributing to Onsightor

Thank you for helping. Bug reports, fixes, translations and guide improvements are all welcome.

## Before you start

- **No support:** issues asking for install, hosting or how-to help are closed. The [install guides](https://onsightor.com/docs) and [FAQ](https://onsightor.com/faq) are the only help.
- **Bugs:** open an issue with your PHP version, hosting type (shared, CloudPanel, VPS…) and the steps to reproduce.
- **Bigger changes:** open an issue first, so we can agree on the approach before you spend time on it.
- **Security problems:** never in a public issue. See [SECURITY.md](SECURITY.md).

## Code

- PHP 8.2+, SQLite, no frameworks and no Composer dependencies. Plain JavaScript in the dashboard.
- Escape every value shown in HTML (`h()` in views), use prepared statements for every query, and keep the tracker small.
- Run the tests before opening a pull request: `php tests/run.php` (tests are kept in the development repository).

## Licence and contributor agreement

Onsightor is released under the GNU Affero General Public License v3 (see [LICENSE](LICENSE)). Onsightor also offers optional paid add-ons, so contributions are accepted under a short contributor agreement: you keep the copyright to your work and grant Onsightor the right to use it in both the open-source version and its other products. The agreement is shown on your first pull request.
