# Security policy

## Supported release

The latest stable release is supported for security review. Site operators should keep WordPress, PHP, themes, plugins and the server platform on supported versions and test updates on a staging site.

## Reporting a vulnerability

Report a suspected vulnerability privately to `admin@sridhatrikrishna.com` with the subject “Staff Attendance Yantra Lite security report”. Do not include staff codes, passwords, database dumps, personal data or exploit details in an unencrypted public issue.

A useful private report includes the affected plugin version, WordPress and PHP versions, reproducible steps, security impact and a safe proof of concept. The publisher should acknowledge receipt, triage severity, coordinate remediation and publish an appropriate advisory after affected users can update.

## Operator security responsibilities

- Use HTTPS and named administrator accounts with strong unique passwords and multi-factor authentication where available.
- Keep the attendance page private, exclude it from caches and supervise the shared computer.
- Restrict staff management, code reveal, reports and CSV files to authorised administrators.
- Protect `wp-config.php`, WordPress secret salts, database backups and exported CSV files.
- Replace a code promptly after suspected disclosure.
- Lock or sign out of the administrator session whenever supervision stops.

The plugin records supervised code submissions. It does not provide biometric, geolocation or device verification and should not be treated as independent proof of identity or presence.
