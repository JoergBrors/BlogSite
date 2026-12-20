# Email delivery and agent user sign-in

Invitations, password resets and the 6-digit security code are sent by email from an address under **brors.net**.

## Configuration
- Sender: environment variable `SECURITY_MAIL_FROM` (default `security@brors.net`). Only addresses in the domains listed in `SECURITY_MAIL_DOMAINS` (default `brors.net`) are allowed.
- Delivery uses the mail service configured under **System → Settings**.
- For reliable delivery, **SPF**, **DKIM** and **DMARC** must be set up for `brors.net` at your mail provider. BlogSite cannot verify this; please check with the provider before inviting people.

## Flow
1. Invite under **Security → Agent users**. The link is valid for 72 hours and single-use.
2. The person sets a password (at least 12 characters). There are no default passwords.
3. Sign-in: password, then the code from the email (5 minutes, 5 attempts, a new one after 60 seconds at the earliest).
4. Forgot password: reset link (60 minutes). All sessions end after a reset.

## If no email arrives
Check the spam folder and the address, look for the send in the audit log, and test the mail settings (“test mail”). Passwords and codes never appear in logs.

## Emergency access
If mail is down, use the **recovery passphrase** of the local interface (administrators only, local only).
