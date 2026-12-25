# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0] - 2026-12-25

### Added

- An email about every uncaught exception, PHP fatal error, failed console command and `critical` log
  record in production, sent at the end of the request through the site's `MAILER_DSN`. Not about 4xx
  errors, mistyped commands and Bolt's maintenance mode.
- One or more recipients (`to`), each with their own email.
- Pages, exit codes and log files are the same as without the extension, also when an email can't be sent.
- A plain-text and an HTML version, for all common email clients. `subject` and `template` in the config change
  them; if your own template fails, the email is sent with the default one.
- Limits: the same error once per `repeat_after` minutes, at most `max_per_hour` emails, and one at a time.
- Passwords, tokens, email addresses and card numbers in error messages are masked. Request data, cookies,
  headers, query strings, the visitor's user and IP address and the arguments of calls are never sent.
- `bin/console error-alerts:test` sends a test email and shows what is wrong with the setup, as does a
  notice on the dashboard.

[Unreleased]: https://github.com/Vondry/bolt-error-alerts/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/Vondry/bolt-error-alerts/releases/tag/v1.0.0
