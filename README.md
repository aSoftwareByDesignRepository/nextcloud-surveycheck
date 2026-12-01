# SurveyCheck

Surveys, polls and votes for Nextcloud (AGPL) — with tracked invitations, verified-anonymous ballots and suggestion polls. App ID: **`surveycheck`**.

The AGPL web app covers internal use (assignments to users, groups and Circles, open links, polls, basic analytics, CSV/ODS export). The external-delivery and automation layer — external e-mail invitations, unlimited links/embeds, custom themes, triggers, reports+ — is licensed per author/manager seat (`SVC2`). The free tier is never time-limited.

Release archives: `make release` / `make release-signed` (see the App Store developer guide). Security reports: [SECURITY.md](SECURITY.md).

## Features

- Internal assignments to users, groups and Circles with due dates, reminders and a participation matrix
- External invitations: per-e-mail single-use links, tracked, with unsubscribe/opt-out honoured at send time
- Open anonymous links, voting codes (paper-ballot model for works councils and member assemblies) and website embeds bound to declared domains
- Three anonymity tiers enforced in the database schema, not in templates: anonymous means unlinkable by construction
- Suggestion polls: respondents propose options (ideas, dates) others vote on — Doodle-style scheduling with a winner view
- Live results with a strict n≥5 floor everywhere, exports (CSV/ODS/PDF board report), trends and quorum/majority view
- Suite triggers: e.g. CSAT on resolved tickets, post-course feedback — surveys nobody had to send manually
- Respondent theming, QR posters, one-tap e-mail voting, kiosk mode
- Translations (English, German), WCAG 2.1 AA, full keyboard support

## Requirements

- Nextcloud 32–35
- PHP 8.2+
- MySQL/MariaDB or PostgreSQL

## Installation

```bash
git clone https://github.com/aSoftwareByDesignRepository/nextcloud-surveycheck.git /path/to/nextcloud/apps/surveycheck
```

Then enable the app in Nextcloud (Apps page or `occ app:enable surveycheck`). The schema and defaults are created by the install repair steps; no manual migration is needed. Outbound mail (invitations, reminders) uses the Nextcloud system mailer.

## Dev

```bash
composer install
composer test:unit          # or: ./vendor/bin/phpunit --testsuite unit
composer test:mutation      # mutation runs on critical + submission modules
```

Integration tests run inside the Docker Nextcloud service from `nextcloud/`:

```bash
docker compose exec -u www-data nextcloud \
  php /var/www/html/custom_apps/surveycheck/vendor/bin/phpunit \
  --configuration /var/www/html/custom_apps/surveycheck/phpunit.xml \
  --testsuite integration
```

## Security / ops notes

- **Respondent data is PII.** Invitation e-mail addresses, tracked participation and non-anonymous answers are personal data; exports leave the instance under manager control. Retention and erasure are handled by the built-in RetentionJob/ErasureService — configure retention in the admin settings.
- **Invitation and voting-code links are bearer secrets.** Single-use invite tokens and paper-ballot voting codes authenticate the respondent; treat exports and QR posters accordingly and rotate/revoke links when a list leaks.
- **Anonymous means unlinkable by construction.** Do not weaken this by logging respondent identities alongside anonymous submissions (reverse proxies, access logs).
- **Multi-node setups:** configure a shared locking provider in Nextcloud (e.g. Redis file locking). Rate-limit counters live in the database and are shared by construction, but the advisory locks around them are not unless Nextcloud locking is shared.
- `TRANSFER_PASSPHRASE` (used by the config-transfer occ commands) is a shared secret for config export/import — never commit it, and rotate it if exposed.

## License

GNU Affero General Public License v3.0 or later — see [LICENSE](LICENSE).
