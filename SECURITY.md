# Security policy

## Reporting a vulnerability

Please do not open a public issue for a security problem.

Use GitHub private vulnerability reporting instead:

1. Open the repository on GitHub.
2. Go to the **Security** tab.
3. Choose **Report a vulnerability** and describe the problem.

Please include:

- The package version and your Laravel and PHP versions.
- Steps to reproduce the problem.
- What you think the impact is.

## What to expect

- We will confirm that we received your report within 5 working days.
- We will tell you whether we accept it as a vulnerability, and why.
- We will work on a fix and agree a release date with you.
- We will credit you in the release notes if you want that.

## What counts as a vulnerability

This package is built to handle sensitive data later: captured prompts, tool results, and model output. These are especially important:

- Data stored without redaction or without encryption, where the docs say it is redacted or encrypted.
- A replay that runs a real tool when it should not.
- Any code path that sends application data to a remote server.
- Any way to read captured data without the application key.

## Supported versions

Only the latest released version gets security fixes while the package is below version 1.0.
