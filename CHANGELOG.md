# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.0.4 - 2026-12-20

### Added

- Respondent-mode preview now also shows the invitation e-mail and the board-report PDF, rendered by the real mail composer and PDF builder, and applies the survey theme to guest-mode previews (US-072 AC-2).
- Quick-filter pills on the surveys list (All / Open / Draft / Scheduled / Closed / Archived with counts), replacing the lone archived checkbox; compare selection survives filtering.
- Quick-filter pills on the participation matrix (by participant status), and a settings section chip bar: settings is now one topic per URL (`/settings/{section}`) with a sidebar sub-list, and each page saves only its own fields.

### Fixed

- Release packaging hardened: the archive now carries every runtime asset (nested `js/vendor` libraries can no longer be dropped by an over-broad build exclude) and a completeness gate fails the build if any is missing.
- The board-report PDF and the QR poster now honor the survey's respondent theme; the QR canvas itself stays light so codes remain scannable.
- Participation and results surfaces no longer print raw database tokens (`assign`, `invite`, `open`, `seed`, `pending`, …) or the internal word "protected": channels, waves, statuses and sources read as plain language, and suppressed values state the n≥5 floor in words.
- Moderation cards show which question a suggestion belongs to and when it was suggested.
- "Decline to participate" on the ballot is a quiet secondary action (still confirmed) instead of the loudest filled button.
- Removing a question is a deliberate action inside Advanced with a confirmation, instead of a filled danger button on every question card.
- Upgrade-backup restore no longer deletes or corrupts sensitive app config (the license key): sensitive values are instance-bound and excluded from the backup, so a restore keeps the live value.

## 1.0.3

First public release. SurveyCheck was developed and iterated privately before
this point; pre-release iterations are not individually tracked here.

### Added

- Survey builder with multi-page questionnaires, draft mode and progress bar
- Internal assignments to users, groups and Circles with due dates, reminders and participation matrix
- External e-mail invitations with per-recipient single-use tracked links, unsubscribe/opt-out at send time, and a monthly free-tier response cap
- Open anonymous links, voting codes (paper-ballot model) and domain-bound website embeds
- Three anonymity tiers enforced in the database schema: anonymous responses are unlinkable by construction
- Suggestion polls: respondents propose options others vote on, including Doodle-style scheduling with winner view
- Live results with strict n≥5 floor, CSV/ODS export, PDF board report, trends, quorum/majority view
- Suite triggers for automated surveys (e.g. CSAT on resolved tickets, post-course feedback)
- Respondent theming (Nextcloud-inherited, presets, contrast-gated custom themes), QR posters, one-tap e-mail voting, kiosk mode
- Background jobs: outbox mail delivery, reminders, scheduled sendouts, membership reconcile, retention, idempotency purge, trigger and alert processing
- occ commands: config export/import/reconcile with passphrase-protected transfer, forms import, pre-upgrade backup
- Install/update repair steps (schema, defaults, pre-update backup) and clean uninstall table drop
- SVC2 license gate: free AGPL tier for internal use, paid per-seat capabilities (external invites, unlimited links/embeds, custom themes, triggers, reports+)
- Translations (English, German), WCAG 2.1 AA, full keyboard support
