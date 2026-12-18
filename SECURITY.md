# Security Policy

## Supported versions

This repository has no stable release yet. Security fixes will target the latest published release line once one is approved.

## Reporting a vulnerability

Do not post exploit details or sensitive information in a public issue. Use GitHub's private vulnerability reporting for this repository when it is available:

https://github.com/gouveatech/persistence/security/advisories/new

Private vulnerability reporting must be enabled in repository settings before the first stable release. If it is unavailable, contact the GouveaTech maintainers through the organization profile and request a private channel.

Please include affected versions, reproduction steps, and impact. Do not include real credentials, customer data, or credential-bearing DSNs.

## Database credentials and diagnostics

Connection configuration objects can contain database usernames and passwords. Do not serialize them, call `var_export()` on them, dump or export them, or include them in logs. PDO exceptions, chained previous exceptions, and stack traces may include connection arguments on PHP 8.1 when exception arguments are enabled. Return only sanitized exception messages to clients and keep detailed diagnostics in a trusted, access-controlled channel.

## Scope

Persistence integrates Core with DataLayer and provides migration execution. It does not provide authentication, authorization, secret storage, automatic HTTP migrations, or row-level tenant isolation. Applications remain responsible for those boundaries.
