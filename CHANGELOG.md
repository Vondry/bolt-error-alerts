# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.1] - 2027-01-01

### Changed

- On Symfony 7, `symfony/http-foundation` `^7.4.28` is required. Symfony 6.4 requirements are
  unchanged.

### Development

- Temporarily ignored the two `api-platform/core` advisories (`PKSA-y368-ctxy-f5hd`,
  `PKSA-18x2-3py2-6t3d`) already fixed in 4.3.24 (`api-platform/core#9107`) while their metadata
  still lists `<4.4.13`, including in the Docker test site.
- Development dependencies updated: Bolt Core 6.1.11, PHPUnit 12.5.52, ECS 13.4.2 and Rector 2.9.8
  (applied `StringClassNameToClassConstantRector` updates).
- Left more room in the memory-limit test for the steps in which PHP allocates memory.

## [1.1.0] - 2026-12-27

### Upgrading

- Nothing to do: no changes in the configuration, and the counts in `var/cache/` go on. Going back to 1.0 works too.
- If your template replaces the whole HTML version, the new list of errors that were held back is only in the
  plain-text version. The variables `heldErrors` and `otherHeldErrors` have it. A template that extends the default
  one shows it without a change; its block is called `heldErrors`.
- A mail server that needs more than 5 seconds (was 10) for one answer now counts as down.

### Added

- The next email names the errors that were held back, by the limits or a failure of the mail server, with class,
  place and count.

### Fixed

- An exception that is answered with a 4xx, as API Platform does with a wrong number of a page, sends no email any
  more. Another status than 500 is the one in the email.
- A text that the mail server refuses only for now (4xx), or that the API of a mail service refuses, no longer stops
  all emails for 10 minutes: the email is sent without the details, as after a refusal for good.
- The memory limit is raised only once in a process, and once more for an error that ends it. An import or a worker
  that logs many errors could go far beyond its limit.
- The extension waits 5 seconds for each answer of the mail server instead of 10. The README says how long an email can
  take in the worst case.

### Security

- Anyone could use up the emails of an hour with a few strange requests, and an error of the site itself was then only
  counted. It is named now, however many others there are.
- Masked as well: values in the output of `print_r()` and `var_dump()`, in fields of a form
  (`login[password]=…`), in XML and in sentences such as `API key: …` or `The option "password" with
  value "…"`, the row in PostgreSQL's "failing row contains", hashes of passwords, private keys and
  webhooks of Slack.
- A long message is no longer cut in the middle of a secret, which then was not recognized.
- An email without the details has no path of the server for a file outside of the project.

## [1.0.1] - 2026-12-26

### Changed

- Requires `monolog/monolog` 3.14 or newer (was 3.9). It fixes two security problems in handlers
  that the extension doesn't use.

### Development

- Tested on PHP 8.6 too.
- Development dependencies updated: PHPStan 2.4.1 and ECS 13.3.28.
- The tests ignore deprecations between other packages, e.g. of Bolt on PHP 8.6. Those of the
  extension still fail them.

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

[Unreleased]: https://github.com/Vondry/bolt-error-alerts/compare/v1.1.1...HEAD
[1.1.1]: https://github.com/Vondry/bolt-error-alerts/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/Vondry/bolt-error-alerts/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/Vondry/bolt-error-alerts/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/Vondry/bolt-error-alerts/releases/tag/v1.0.0
