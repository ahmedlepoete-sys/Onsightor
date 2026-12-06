# Security policy

## Reporting a vulnerability

Please report security problems privately through the contact form at **https://onsightor.com/contact**, choosing **"A security issue"**. Don't open a public issue, and please don't share details publicly until a fix is released.

- We confirm receipt within 2 working days.
- Critical issues are fixed within 72 hours where possible.
- Fixes ship as signed releases on onsightor.com; the changelog credits the reporter (if you wish) without exploit details.

## Supported versions

Only the latest release receives security fixes. Update from your dashboard under **Manage → Updates**.

## Release integrity

Every release package is signed (Ed25519). Installs from 1.0.2 onward refuse update packages that aren't signed by Onsightor or that were changed after signing.
