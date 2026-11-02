# Unstuck Engineering

Source repository for the Unstuck Engineering website and its request-a-CV service.

## Architecture

- Static website pages, including `cv-request.html`, are deployed to `/unstuckengineering.com/htdocs/`.
- `server/cv-request-handler.php` is the backed-up PHP source for the live `cv-request-handler.php`.
- The PHP backend sends confirmation emails and selected CV PDFs through the host SMTP service, then records confirmed successful sends and emails private notifications.
- Persistent statistics count successful sends, unique recipients via keyed HMAC identifiers, and per-CV variant sends. They do not measure opens or downloads.

## Source versus production data

**Git is the source-code backup, not a complete disaster-recovery backup.** The actual SMTP configuration, statistics secret, counters, audit logs, pending requests and CV PDFs remain on the hosting server. Configuration examples in `server/config/` are placeholders, not live credentials and must not be deployed as replacements.

**Critical boundary:** Never retrieve, display, edit, overwrite, or commit `.security-check-rewrite/unstuck-mail-config.php`, the existing production SMTP configuration. Never commit real credentials, `cv-stats-config.php`, `cv-stats.json`, logs, pending requests, or visitor data.

## Deployment and recovery

See [docs/DEPLOY-AND-RECOVERY.md](docs/DEPLOY-AND-RECOVERY.md) for the exact SFTP paths, syntax check, backup, test and rollback process. Do not assume Git and production are identical without verifying. Changes to Git do not deploy themselves.

Reinstalling application source and rebuilding configuration restores functionality, but preserving historical unique-recipient counts requires **both** the original private statistics secret and the matching `cv-stats.json` data, restored securely outside Git.

## Outstanding security checks

- Confirm `.security-check-rewrite/` denies public HTTP access without fetching any secrets.
- Review leftover public test/backup endpoints.
- Set and document appropriate privacy notice, retention and deletion rules for pseudonymous statistics.
- Maintain encrypted, access-controlled private recovery backups outside Git.

The production host and its private configurations must not be altered as part of documentation updates.
