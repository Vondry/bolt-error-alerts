# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- An email about every uncaught exception, PHP fatal error, failed console command and `critical` log
  record in production, sent at the end of the request through the site's `MAILER_DSN`. Not about 4xx
  errors, mistyped commands and Bolt's maintenance mode.
- One or more recipients (`to`), each with their own email.
- A plain-text and an HTML version, for all common email clients. `subject` and `template` in the config change
  them; if your own template fails, the email is sent with the default one.
- Limits: the same error once per `repeat_after` minutes, at most `max_per_hour` emails, and one at a time.
- Passwords, tokens and email addresses in error messages are masked. Request data, cookies, headers,
  query strings, users, IP addresses and arguments are never sent.
- `bin/console error-alerts:test` sends a test email and shows what is wrong with the setup, as does a
  notice on the dashboard.

[Unreleased]: https://github.com/Vondry/bolt-error-alerts/commits/main
