# Security Policy

## Reporting a vulnerability

Please do not report security vulnerabilities in public issues, discussions or pull requests.

Report them privately on GitHub instead: [open a security advisory](https://github.com/mailbat/mailbat/security/advisories/new) (the **Security** tab of the repository, then **Report a vulnerability**). Only the maintainers can see it.

Please include:

- the version of Mailbat (shown in the footer of the sidebar, or `MAILBAT_VERSION`) and how it is installed (Docker or native),
- the steps to reproduce the issue, or a proof of concept,
- what an attacker could do with it, and whether they need an account (and which permissions).

You can expect an answer within 3 working days. We let you know whether the report is accepted, keep you updated while the fix is being prepared, and credit you in the advisory and the changelog unless you ask us not to. Please give us the time to release a fix before you disclose the issue.

## Supported versions

Security fixes are released for the latest minor version only, as a new patch version (for example `1.4.1` after `1.4.0`). Before `1.0`, only the latest release gets them.

| Version | Security fixes |
| --- | --- |
| Latest minor release | ✓ |
| Older releases | ✗ |

To get the fixes, keep your installation up to date: `sudo bash /opt/mailbat/install.sh update` (see the [README](README.md)).

## Scope

In scope: the Mailbat application, its Docker image and the installation scripts in this repository.

Out of scope: vulnerabilities in the dependencies that are already reported upstream (they are fixed by updating the dependency), and issues that need access to the server or to a super admin account.
