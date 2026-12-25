# Calendar Connections fixture tests

These scripts are for **disposable WordPress installations only**. Activate the
`Milestone-2` plugin and define `BBE_TEST_FIXTURE` as `true` in the fixture's
`wp-config.php`. The tests create suites and other records; do not run them on
a production database. Set `WP_ROOT` to that installation's directory.

```sh
WP_ROOT=/path/to/disposable-wordpress php tests/calendar-sync/wordpress-integration.php
WP_ROOT=/path/to/disposable-mysql-wordpress php tests/calendar-sync/mysql-concurrency.php
```

The integration test uses mocked HTTP responses. The concurrency test requires
MySQL or MariaDB, native PHP and `proc_open`; it starts short-lived workers and
uses a barrier to coordinate them. The no-cURL test requires a PHP configuration
without the cURL extension:

```sh
WP_ROOT=/path/to/disposable-wordpress php tests/calendar-sync/no-curl.php
```

To test the real WordPress Requests/cURL hook chain without contacting an
external service, start a local fixture server on port 8080 in a separate
terminal, then run the transport test:

```sh
php -S 127.0.0.1:8080 tests/calendar-sync/http-fixture.php
WP_ROOT=/path/to/disposable-wordpress php tests/calendar-sync/http-transport.php
```

An optional TLS check uses a local self-signed certificate. Stop the HTTP
fixture server first; create a temporary certificate and start this server in a
separate terminal:

```sh
mkdir -p /tmp/bbe-tls-fixture
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=127.0.0.1' \
  -addext 'subjectAltName=IP:127.0.0.1' \
  -keyout /tmp/bbe-tls-fixture/key.pem -out /tmp/bbe-tls-fixture/cert.pem
openssl s_server -accept 127.0.0.1:8080 -cert /tmp/bbe-tls-fixture/cert.pem \
  -key /tmp/bbe-tls-fixture/key.pem -www -quiet
```

In another terminal, point `WP_ROOT` to the disposable installation and run
both phases. The second phase temporarily changes **that fixture's** CA bundle
and restores it on exit; never do this to a production installation.

```sh
export WP_ROOT=/path/to/disposable-wordpress
php tests/calendar-sync/tls-transport.php
ca="$WP_ROOT/wp-includes/certificates/ca-bundle.crt"
cp "$ca" /tmp/bbe-tls-fixture/original-ca.pem
trap 'cp /tmp/bbe-tls-fixture/original-ca.pem "$ca"' EXIT
printf '\n' >> "$ca"; cat /tmp/bbe-tls-fixture/cert.pem >> "$ca"
BBE_TLS_CERT_TRUSTED=1 php tests/calendar-sync/tls-transport.php
cp /tmp/bbe-tls-fixture/original-ca.pem "$ca"; trap - EXIT
```

The transport tests deliberately invoke the private request method with a
loopback address and temporarily relax WordPress's loopback filter. Normal
imports perform their public-address check before reaching that method. These
fixture tests do not test the live Airbnb or Vrbo services or production
hosting, and do not wait for the five-minute stale-lock lease to elapse.
