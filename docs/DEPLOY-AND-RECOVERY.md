# Unstuck Engineering — CV backend deployment and recovery

This package is a **source backup**. It makes no changes to the live website.

## Verified paths from the operator's SFTP session
- SFTP host: `eolani.shared.1984.is`; port `2222`
- SFTP user: `matthew@unstuckengineering.com`
- Live webroot: `/unstuckengineering.com/htdocs/`
- Live handler: `/unstuckengineering.com/htdocs/cv-request-handler.php`
- Private storage (currently inside webroot, protected by host rules): `/unstuckengineering.com/htdocs/.security-check-rewrite/`
- Mail configuration: `.security-check-rewrite/unstuck-mail-config.php` — **never retrieve, print, overwrite or commit**
- Statistics configuration: `.security-check-rewrite/cv-stats-config.php` — **never commit**
- Persistent statistics: `.security-check-rewrite/cv-stats.json` — **never commit**
- Audit log: `.security-check-rewrite/cv-events.jsonl` — **never commit**

## Safe manual release procedure (only when a change is explicitly approved)

1. Confirm the expected source file and compare against the currently deployed handler; do not assume the repo is up-to-date.
2. Run `php -l server/cv-request-handler.php` locally.
3. Connect with `sftp -P 2222 -o User=matthew@unstuckengineering.com eolani.shared.1984.is`.
4. At the `sftp>` prompt, use `cd /unstuckengineering.com/htdocs` and `lcd /tmp` and `get cv-request-handler.php cv-request-handler.php.production-backup-YYYYMMDD` to back up the live handler (replace YYYYMMDD with today's date).
5. Only then, if explicitly approved, upload the tested source handler. Do **not** upload configuration templates.
6. Exercise an end-to-end CV request using an address you control, and confirm PDF delivery, notifications and counters.
7. To roll back, reconnect to SFTP, `cd /unstuckengineering.com/htdocs`, and `put /tmp/cv-request-handler.php.production-backup-YYYYMMDD cv-request-handler.php` (use the actual saved filename). Rollback must be at the `sftp>` prompt, not the Bash prompt.

Note: `put` and remote `cd` work inside SFTP. `lcd` chooses the local download directory. Avoid using `~` in SFTP local paths; absolute WSL paths are more reliable.

## Recovery scope and limitations

Git holds the PHP source, configuration **examples** and documentation. It does **not** hold the production secrets or private runtime data.

Reinstalling the PHP application and recreating valid configuration restores functionality, but **restoring historical unique-recipient statistics requires both the original `stats_secret` from the private statistics configuration and its corresponding `cv-stats.json`**. A new secret causes previously seen email addresses to hash differently. A new statistics file resets the counters.

Keep any recovery copies of the actual private configuration and statistics data encrypted and access-controlled **outside Git**. The existing SMTP configuration must not be retrieved, inspected, modified or overwritten as part of routine maintenance. If a credential is lost, recover it through an approved secure channel or issue a replacement; do not look for it in repository history.

## Privacy and hardening work still outstanding

- Confirm via a non-secret test resource that the private directory denies HTTP access. Never attempt to view secret contents over HTTP to test this.
- Ensure old test endpoints, backup files and probes under `htdocs` are not publicly accessible; review before removal.
- Update the website privacy notice to disclose pseudonymous recipient deduplication, purpose, retention and deletion rules before wider use.
- Because the current unique-ID set has no expiry, specify and implement an appropriate retention policy before claiming GDPR-compliant retention.
- Ensure private application data is backed up securely outside Git.

## What is actually counted

After a confirmation link is used and the SMTP server accepts the CV email, the handler records total successful sends, unique recipient hashes and per-variant send totals. This does **not** establish whether recipients actually opened or downloaded attachments.
