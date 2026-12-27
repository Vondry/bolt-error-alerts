# Error Alerts for Bolt CMS

Emails you when a Bolt 6 site in production breaks, with what you need to find the error and without what must not
leave the server.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/email-dark.png">
  <img src="docs/email-light.png" alt="The email: name of the site, exception with its message and place, time, request and status, the cause, and the stack trace with the site's own code in bold" width="600">
</picture>

*The default email. The [subject](#subject) and the [template](#template) are yours to change.*

- **What needs attention at once**: uncaught exceptions (error 500), PHP fatal errors (out of memory and timeouts
  included), failed console commands and cron jobs, and everything logged as `critical` or worse
- **Nothing else**: no 403, 404 or other 4xx, no mistyped console commands, and no visitors of a site in Bolt's
  maintenance mode
- **Fast**: next to nothing happens in a request without an error. An email is sent at the end of the request, when
  PHP-FPM has already given the visitor the page
- **No flood**: the same error once an hour, and at most 10 emails an hour, whatever happens. The next email says how
  often the error happened in the meantime, and names the errors that were held back
- **Private**: no request data, cookies, headers, query strings, users or IP addresses. Passwords, tokens and email
  addresses in error messages are masked
- **Works when Bolt doesn't**: with the database down, or with a mistake in `config/bolt/`
- **Only an addition**: every error is in your log files as before, whether or not an email is sent
- Tells you on the dashboard when it can't send, and `bin/console error-alerts:test` shows why

It uses the site's own `MAILER_DSN`. No service to sign up for, no third party.

## Requirements

- Bolt CMS `^6.0`, PHP `>=8.2`
- A working `MAILER_DSN`, as for Bolt's password reset emails

## Installation

```bash
composer require tomvondracek/bolt-error-alerts
bin/console extensions:configure --with-config
```

`extensions:configure` copies the wiring to `config/packages/extension_bolt-error-alerts.yaml`, and `--with-config` the
configuration to `config/extensions/tomvondracek-erroralerts.yaml`. Set there who gets the emails:

```yaml
to: admin@example.com
```

or several people:

```yaml
to:
  - admin@example.com
  - Agency <support@example.com>
```

Everyone gets their own email, so an address that the mail server refuses doesn't keep it from the others. It is named
in PHP's error log and by `error-alerts:test`.

Then clear the cache and send a test email, on the server:

```bash
bin/console cache:clear
bin/console error-alerts:test
```

Until `to` is set, nothing is sent and the dashboard shows a notice.

If Composer refuses because of an older Symfony in your site, update it along with the extension: add `-W` to
`composer require`. The older patch releases have known vulnerabilities.

## Configuration

`config/extensions/tomvondracek-erroralerts.yaml`:

```yaml
enabled: true      # false = nothing is sent
to: []             # one address or a list: [ 'admin@example.com', 'Agency <support@example.com>' ]
from: ~            # empty = the sender of Bolt's password reset emails (reset_password_settings/mail_from)
subject: '[Bolt Error for {name}]: {title}'  # see "Subject" below
template: ~        # your own Twig template, see "Template" below
repeat_after: 60   # minutes (1–1440) before the same error is sent again
max_per_hour: 10   # emails in an hour (1–60), to each recipient
```

A `tomvondracek-erroralerts_local.yaml` next to it overrides single values, as for other Bolt extensions. An unknown key
or a wrong value is an error that the dashboard and `error-alerts:test` show.

Changes apply at once, without clearing the cache.

## The email

Every email has a plain-text and an HTML version. The HTML is made for email clients: tables and inline styles, no
images, fonts or links, a layout for phones, and dark mode where the client supports it. The text version looks like
this:

```
Subject: [Bolt Error for My site]: GatewayException: Payment of ***@*** failed

An error on My site (example.com) needs attention.

----------------------------------------

App\Payment\GatewayException: Payment of ***@*** failed
  in src/Payment/Gateway.php:42

Time:    2026-12-25 10:00:00 CET
Log:     request.CRITICAL
Request: POST /order
Route:   order
Status:  500

Stack trace:
#0 src/Controller/OrderController.php:31 App\Payment\Gateway->charge()
…

Happened 41 times more since the last email about it.
```

`bin/console error-alerts:test` sends an example with all parts, so you can see what your changes look like.

### Subject

```yaml
subject: '[Bolt Error for {name}]: {title}'
```

| Placeholder | Value |
|---|---|
| `{title}` | The error, such as `RuntimeException: Broken`, with `(+2 more)` for several |
| `{name}` | `sitename` in `config/bolt/config.yaml`, or else the host |
| `{host}` | The host of `canonical` there, or else the name |

Keep the quotes: YAML would read `[` and `{` as something else. The host of the request is not used, because anyone can
make one up.

### Template

Set `template` to a Twig template of your own, for example `emails/error.html.twig` in your theme:

```yaml
template: '@theme/emails/error.html.twig'
```

It can extend the default one and change only a part. The blocks are `styles`, `preheader`, `header`, `alert` (once for
each error), `heldErrors` (the list of errors that were held back) and `footer`, the colors `accent` and
`accentInDarkMode`:

```twig
{% extends '@bolt-error-alerts/email.html.twig' %}
{% set accent = '#0f766e' %}

{% block footer %}Questions? Call Jane.{% endblock %}
```

A template that extends nothing replaces the whole HTML version. The plain-text version stays as it is: it is what is
left when a template or Twig fails. The variables are listed at the top of
[`templates/email.html.twig`](templates/email.html.twig). They are masked already, but still text that a visitor may have
written: don't use `|raw` on them.

If the template fails, the email is sent with the default one; if Twig itself doesn't work, as plain text. If the template
uses up the memory or never ends, the next attempt after 10 minutes has the default one. The dashboard and
`error-alerts:test` say what is wrong. `@theme/` works everywhere; a path without it is only found in the project's
`templates/`.

### The same error

"The same error" is the same exception class from the same file and line, or the same log message before its
placeholders are filled in. For errors that a library throws, the code that called it counts too: your own, or else the
first of another package. So one failed SQL query doesn't hide the others. A database that is down is one error.

### Errors that were held back

Bolt answers some strange requests with an error 500, and anyone can send them: a few of them can use up the emails of
an hour. So the next email names every error that was held back in the meantime, by the limits or because an email
failed:

```
Held back since the last email, by the limits or a failure of the mail server: 151 emails.
- LogicException in src/Shop/Stock.php:12 (144 times)
- QueryException in vendor/doctrine/orm/src/Query.php:77, called in src/Shop/Orders.php:31 (1 time)
- TypeError in vendor/bolt/core/src/Utils/Sanitiser.php:68 (6 times)
```

The list has room for up to 30 of them. Those where the site's own code is involved come first, then those that happened
most often; the rest is counted as "others". It has only the class and the place, no text that a visitor may have
written. Your log files have the details.

## Your own alerts

Log what needs attention as `critical`, with placeholders instead of variables in the message:

```php
$this->logger->critical('Order {order} was paid but not saved', ['order' => $id, 'exception' => $exception]);
```

Only the message, its placeholders and the exception are sent, not the rest of the context.

## What it can't report

- **A site that can't start at all**: a broken container, a missing `vendor/`, PHP or the web server down. Use an uptime
  check for that, too.
- **Errors that never reach PHP or are handled without an exception**, such as a 403 of nginx, or a JSON response with
  an error status.
- **Without a usable `MAILER_DSN`**: missing, invalid, `null://`, or still the default `smtp://localhost` with no mail
  server there. The site works as before; the dashboard and `error-alerts:test` say what is wrong.
- **A mail server that is down.** The attempt is logged in PHP's error log, the dashboard shows a notice until an email
  goes out again, and the next attempt is at the earliest after 10 minutes. The visitors get the usual pages.
- **Two errors at the same moment.** One email is sent at a time, so that a slow mail server can't keep all of PHP's
  processes busy. The next email only names an error of these seconds; it is in the log, and sent when it happens
  again. An email has room for five different errors of one request and says how many more there were.
- **An error that was held back, until the next one.** The list of errors that were held back comes with the next email,
  and that needs another error.
- **Commands that fail quietly**: those that return an exit code without an exception. A command that never ends, such
  as `messenger:consume`, sends only when it stops.

## Security and privacy

- An email is made from a fixed list of facts: time, log channel, method, path, route, status, name of the command,
  exceptions and a stack trace without arguments. Nothing else is read from the request.
- In messages and paths these are masked: user and password in a DSN or URL, query strings of URLs, values of anything
  called password, token, secret, API key and the like (also as an option of a command, a field of a form, in XML and in
  the output of `print_r()`), authorization headers, private keys, hashes of passwords, JSON Web Tokens, UUIDs, webhooks
  of Slack, long random strings such as the token of a password reset link, card numbers, the values in a database's
  "duplicate entry" message, the row in PostgreSQL's "failing row contains", and email addresses. This is a safety net
  and no guarantee: names, phone numbers and IP addresses in an exception message are sent, and so is "wrong password
  hunter2". Don't put personal data there.
- Everything in the HTML version is escaped, and every message is one line without control characters. An error message
  can't add markup, email headers or made-up lines.
- The recipients come only from the config file, never from a request.
- A visitor can't keep an error secret with text that a spam filter refuses, for good or for now: the email is then sent
  without the details, once.
  This doesn't work with `failover(…)` or `roundrobin(…)` in `MAILER_DSN`, which don't say why a server refused it.
- The notice on the dashboard says what to do, without paths of the server or content of the config file.
- When it can't keep count of the emails (`var/cache/` is not writable), it sends none rather than a flood, and says so
  in PHP's error log and on the dashboard.

## Good to know

- Errors are sent in the `prod` environment. For another one, such as `staging`, add this to the project's
  `config/packages/monolog.yaml`:

  ```yaml
  when@staging:
    monolog:
      handlers:
        bolt_error_alerts:
          type: service
          id: Tomvondracek\ErrorAlerts\Log\AlertHandler
  ```
- The counts are in `var/cache/<env>/error_alerts.<user id>.json`, one file per system user. After `cache:clear` they
  start again, so an error that a deployment didn't fix is reported at once. The file has hashes, times and counts, and
  the class and place of errors that were held back.
- Commit `config/services_bolt.yaml` together with `config/packages/extension_bolt-error-alerts.yaml`, if your project
  has them in git: the second needs the first.
- Several servers behind a load balancer count for themselves, so each of them sends its own emails.
- Without PHP-FPM (`mod_php`) the visitor of a broken page waits for the mail server; with PHP-FPM, only one PHP process
  does. The extension waits 5 seconds for each answer, and starts nothing else (the next recipient, or the same one
  without the details) after 10 seconds. So a mail server that doesn't answer costs up to about 15 seconds. There is no
  limit for the whole email, because Symfony's mailer has none: an email needs 6 answers, or 12 with encryption and a
  login, so a server that takes nearly 5 seconds for each of them can cost about a minute.
- To report an error when the memory is used up, the extension raises the memory limit of that one process, if less than
  32 MB are left: once for an error that is logged, and once more for the one that ends the process. Without it, Symfony
  shows and logs nothing when many small objects fill the memory. If your server fixes the limit
  (`php_admin_value[memory_limit]`), only an error about one big allocation is reported.
- Everything else is as without the extension, also when an email can't be sent: the same pages, the same exit codes of
  commands, and every error, complete and unmasked, in your log files. The emails are only an addition, so the log is
  the place to look for the details. A test compares a site with and without the extension.

## Development

```bash
composer install

vendor/bin/phpunit
vendor/bin/ecs check
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/rector process --dry-run
```

```bash
composer test:docker
```

needs Docker. It installs a new Bolt website with this extension, breaks it, and reads the emails from the inboxes of a
real mail server over IMAP (`tests/Docker/`). CI does the same.

`tests/Bolt/` runs Bolt's own kernel in production, wired by the files the extension ships, and breaks it in every way
described above.

To try it in a Bolt project from a local checkout:

```bash
composer config repositories.error-alerts '{"type":"path","url":"../bolt-error-alerts"}'
composer require tomvondracek/bolt-error-alerts:@dev
bin/console extensions:configure --with-config
```

### Layout

| Path | What |
|---|---|
| `src/Log/AlertHandler.php` | Monolog handler: collects `critical` records. `config/services.yaml` adds it to the loggers |
| `src/Log/OutOfMemory.php` | Room for the report when the memory is used up |
| `src/Log/ErrorLog.php` | PHP's error log, for failures of the extension itself |
| `src/Alert/AlertFactory.php` | What is urgent, and the text of an alert |
| `src/Alert/Scrubber.php` | Masks secrets and personal data, in linear time |
| `src/Alert/PendingAlerts.php` | The errors of the current request |
| `src/Delivery/SendAlertsSubscriber.php`, `src/Delivery/AlertSender.php` | Send at the end of a request or command, and never fail |
| `src/Delivery/Throttle.php`, `src/Delivery/ThrottleState.php` | The limits, in one small locked file |
| `src/Delivery/EmailFactory.php`, `templates/email.html.twig` | The email: subject, text and HTML |
| `src/Delivery/AlertMailer.php` | Sends it to every recipient |
| `src/AlertsConfig.php`, `src/AlertsConfigLoader.php` | Typed config with defaults, loaded like Bolt's `ConfigTrait` |
| `src/BoltSettings.php` | Site name, sender and maintenance mode, also when Bolt's config is broken |
| `src/Setup/`, `src/Command/TestCommand.php` | What keeps alerts from being sent: dashboard notice and `error-alerts:test` |

## License

MIT
