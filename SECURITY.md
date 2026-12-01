# Security Policy

## Supported versions

We support the latest published SurveyCheck release on the currently supported Nextcloud majors listed in `appinfo/info.xml`.

## Reporting a vulnerability

Please email **info@software-by-design.de** (or use GitHub Security Advisories on this repository) with a description and steps to reproduce. Do not open a public GitHub issue for security reports.

We aim to acknowledge reports within a few business days.

## Operator notes

- **Respondent data is PII.** Invitation e-mail addresses, tracked participation and non-anonymous answers are personal data. Result exports (CSV/ODS/PDF) leave the instance under manager control — treat downloads accordingly and configure retention in the admin settings.
- **Anonymity tiers are enforced in the schema.** Do not undermine them operationally: reverse-proxy or access logs that record IPs next to anonymous ballot URLs can re-link what the database cannot.
- **Invitation links and voting codes are bearer secrets.** Single-use invite tokens and paper-ballot codes authenticate the respondent. QR posters and code printouts must be handled like ballots; revoke links when a recipient list leaks.
- **Rate limiting** uses privacy-preserving HMAC buckets (daily rotating salt, no stored IPs). On multi-node setups configure shared Nextcloud locking (e.g. Redis) so the locks around the counters hold across nodes.
- **`TRANSFER_PASSPHRASE`** (config transfer occ commands) is a shared secret — never commit it, rotate it if exposed, and treat config exports as sensitive: they contain organisational settings.
