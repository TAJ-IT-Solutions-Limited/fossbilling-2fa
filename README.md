# TAJHOST Two-Factor Authentication for FOSSBilling

Two-factor authentication (2FA) for [FOSSBilling](https://fossbilling.org) staff and clients, using standard authenticator apps. It also generates one-time backup codes.

Built and maintained by [TAJHOST](https://tajhost.com), the web hosting and IT services brand of TAJ IT Solutions Limited, a company registered in Malta. TAJHOST runs this extension on its own FOSSBilling installation.

## Features

- **TOTP (RFC 6238).** Works with Google Authenticator, Microsoft Authenticator, Authy, 1Password, Bitwarden, and any other TOTP app. Setup uses a QR code or a manually entered key.
- **Backup codes.** Each account gets 10 single-use recovery codes. They are stored hashed with `password_hash()` and shown only once. Users can regenerate them.
- **Staff.** 2FA can be made **mandatory** (the default). A staff member without 2FA is redirected to the setup page until they enable it, and cannot turn it off. The module also refuses other admin API calls when FOSSBilling fires `onBeforeAdminApiCall`. Version 0.8.9 does not fire that event, so the page redirect remains the enforcement that actually runs there.
- **Clients.** 2FA is **optional**. It is turned on from the client area, and a card on the dashboard suggests enabling it.
- **Brute-force protection:**
  - Every third wrong code locks the account, and so does the 10th. The counter is kept. Below 10 the lock is 15 minutes (failures 3, 6 and 9). From 10 to 14 it is 30 minutes (failures 10 and 12). From 15 up it is 60 minutes (15, 18, 21, …). Any other wrong code only says the code is invalid. A successful authenticator code or backup code resets the counter to 0, so the next lock is again the third new failure. The message is "Too many wrong codes. Try again in 15 minutes." Arabic uses `__pluralTrans` so 1, 2, 4 and 15 minutes each take the right plural. The login form sends the page locale with the code, because the guest login request can otherwise stay on the default language. On an Arabic, Persian, Hebrew or Urdu page the toast text is wrapped in U+202B and U+202C, because the core toast sets textContent and cannot take dir. Every visible 2FA string, including that message, is in `docs/locale/ar_SA.po` and has to be merged into the live catalogue.
  - An older or already used time step is rejected. A reused code tells the user to wait for the next code, writes one activity line, and does not count toward the lock. A code that is still inside the clock window is never old enough to be treated as a new login.
  - The login request itself still counts against FOSSBilling's per-IP `api_login` limit (10 per hour, fixed window). A wrong code does not spend a second token on that same limit.
- **Secrets encrypted at rest** with FOSSBilling's built-in `crypt` service.
- **Administration.** Staff with the `manage` permission can see who has 2FA and reset it for a staff member or client who lost their phone.
- **No core changes.** The extension uses only FOSSBilling's official extension points:
  - login events (`onAfterAdminLogin` and `onAfterClientLogin`)
  - widget slots
  - the module API
- **No external services, no Composer dependencies.** It works fully offline, including QR code generation.

## Requirements

- FOSSBilling **0.8.9 or newer within 0.8.x** (tested on 0.8.9; not 2.x yet). The extension directory does not accept a maximum version, so the ceiling is this document, not `manifest.json`.
- PHP 8.3 or newer, which FOSSBilling 0.8.9 itself requires.
- The directory package includes `icon.svg` at the module root: a shield, a lock, and six bars, in gold `#B8902C` on dark. The grey file under `src/assets/` stays out of the archive.

## Installation

### From the FOSSBilling admin panel

1. Go to **Extensions**.
2. Find **TAJHOST Two-Factor Authentication**.
3. Click **Install**, then **Activate**.

### Manually

1. Download `tajhost2fa-1.0.5.zip` (or the latest `tajhost2fa-<version>.zip`) from the [Releases](https://github.com/TAJ-IT-Solutions-Limited/fossbilling-2fa/releases) page or the FOSSBilling extensions directory, or build it with `php bin/package.php`. The archive has no wrapping folder and no `src/` prefix. It stays under 5 MiB.
2. Extract it to `modules/Tajhost2fa/` in your FOSSBilling installation. `manifest.json` and `icon.svg` must end up at `modules/Tajhost2fa/manifest.json` and `modules/Tajhost2fa/icon.svg`.
3. In the admin panel, go to **Extensions → Tajhost2fa → Activate**.

After activation, every staff member is asked to set up 2FA on their next page load. Set up your own account first.

## How it works

1. The user enters email and password as usual.
2. FOSSBilling verifies the password and fires `onAfterAdminLogin` or `onAfterClientLogin`, before it creates the session.
3. If the account has 2FA enabled, the module checks the `tajhost2fa_code` field. If the field is missing, it aborts the login with error `2001`.
4. The login form starts with the code field hidden. It opens only when the module returns `2001`, `2002`, or `2003`, then focuses the field. Any other error, including a wrong password, leaves the field hidden and shows the normal message. Error `2001` opens the field without an error toast.
5. If the code is wrong, the login is aborted with error `2002`. After too many attempts it returns `2003` (locked).

Because the check runs **after** the password check, the login form never reveals whether an account has 2FA enabled to someone who doesn't know the password.

### API logins

Integrations that call the login API directly must send `tajhost2fa_code` with `email` and `password`:

```json
POST /api/guest/client/login
{ "email": "user@example.com", "password": "…", "tajhost2fa_code": "123456" }
```

API **tokens** (HTTP Basic auth with an API key) are machine credentials and are not affected.

## Settings

Go to **System → Two-Factor Authentication**. The page is also linked as the module's settings page under Extensions.

| Setting | Default | Description |
|---|---|---|
| Require 2FA for all staff members | On | Forces every staff member to enrol, and prevents them from disabling it. |
| Allow clients to enable 2FA | On | When off, clients cannot enrol, and existing client 2FA is no longer checked. |
| Name shown in the authenticator app | Company name | The "issuer" label shown in the app. |

## Recovery

- **A client or staff member lost their phone:** they can sign in with a backup code. Otherwise, a staff member with the `manage` permission opens **System → Two-Factor Authentication** and clicks **Reset**. A staff member cannot reset their own 2FA. The reset is logged with the acting admin and emailed to the account. Saving settings also requires the `manage` permission.
- **The only administrator is locked out:** remove their 2FA from the database, then set it up again:

  ```sql
  DELETE FROM tajhost2fa WHERE user_type = 'admin' AND user_id = 1;
  ```

## Module API

| Role | Method | Description |
|---|---|---|
| admin / client | `tajhost2fa_status` | Own 2FA status |
| admin / client | `tajhost2fa_setup_start` | Start enrolment (returns the secret and `otpauth://` URI) |
| admin / client | `tajhost2fa_setup_confirm` (`code`) | Finish enrolment (returns the backup codes) |
| admin / client | `tajhost2fa_disable` (`code`) | Disable own 2FA |
| admin / client | `tajhost2fa_backup_codes_regenerate` (`code`) | New backup codes |
| admin | `tajhost2fa_settings` | Current settings |
| admin (manage) | `tajhost2fa_staff_overview` | 2FA status of all staff |
| admin (manage) | `tajhost2fa_client_list` | Clients with 2FA enabled |
| admin (manage) | `tajhost2fa_staff_reset` (`id`) / `tajhost2fa_client_reset` (`id`) | Remove 2FA from an account |
| admin (manage) | `tajhost2fa_client_status` (`id`) | 2FA status of one client |

## Known limitations

- **Login history.** FOSSBilling's login history is written when the password is verified. A login attempt that fails the 2FA step can therefore still appear in *Activity → Login history*.
- **Custom themes.** A theme that removes the `admin.staff.login.form.after` or `client.page.login.form.after` widget slots from its login templates also removes the code field. Custom login forms can instead add an input named `tajhost2fa_code`.

## Changelog

The full history is in [CHANGELOG.md](CHANGELOG.md).

- **1.0.5:** package metadata only (author link). No code change.
- **1.0.4:** documentation and package metadata only. Requirements are FOSSBilling 0.8.9 and PHP 8.3. No code change.
- **1.0.3:** the code field is shown on the first load when 2FA is in use, so a normal sign-in is one request. A successful password check resets FOSSBilling's login rate limiter for that IP.
- **1.0.2:** escalating locks (every third wrong code: 15, 30, then 60 minutes), Arabic plural forms in the lock message, and an activity line for each wrong code, lock, reused step and backup code.
- **1.0.1:** settings page permission for FOSSBilling 0.8.9, replayed codes refused, a staff member cannot reset their own 2FA, and the directory package layout.
- **1.0.0:** first release.

## About TAJHOST

[TAJHOST](https://tajhost.com) provides cPanel hosting, domain registration, SSL certificates and business email, together with IT infrastructure and security services. TAJHOST is a brand of TAJ IT Solutions Limited (registered in Malta, company no. C 117054). For questions, bug reports or custom FOSSBilling development, open an issue or contact us through [tajhost.com](https://tajhost.com).

## License

Apache License 2.0. See [LICENSE](LICENSE).

This product includes [QR Code Generator for JavaScript](https://github.com/kazuhikoarase/qrcode-generator) by Kazuhiko Arase, licensed under the MIT license (`src/assets/qrcode.min.js`).
