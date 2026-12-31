# Security Policy

## Supported versions

Security fixes are applied to the latest release of koha-mam and to the `main` branch. Older releases do not receive security updates, so please check that the problem still exists in the latest release.

| Version | Supported |
| --- | --- |
| Latest release (currently 1.2.x) | Yes |
| Older releases | No |

## Reporting a vulnerability

Please do not report security vulnerabilities through public GitHub issues.

Report it privately with [Report a vulnerability](https://github.com/tahir242/koha-mam/security/advisories/new) under the Security tab. That keeps the report private until a fix is ready.

A useful report includes a description of the vulnerability and its impact, the MAM, plugin and Koha versions affected, and steps to reproduce it. Please remove real credentials, tokens, patron data and other secrets from anything you share.

## What to expect

The maintainer will acknowledge your report, investigate, and work on a fix. Please allow a reasonable opportunity to release a fix before disclosing the issue publicly. Reporters who act in good faith will be credited unless they prefer to remain anonymous.

## Scope

This policy covers the MAM application code in this repository. Areas of particular interest:

- sign-in from Koha, staff sessions and permissions
- upload validation, malware scanning and media processing
- media delivery: signed links, access to unpublished or restricted media, and access to originals
- the public viewer and its view-counting tokens
- the use and storage of the Koha API credentials

Report problems in the Koha plugin to [koha-media-manager](https://github.com/tahir242/koha-media-manager/security/advisories/new). Vulnerabilities in Koha itself, in third-party dependencies, or in a particular library's server configuration are out of scope here and should be reported to the relevant project or administrator. If you are not sure, report it privately and we will help route it.
