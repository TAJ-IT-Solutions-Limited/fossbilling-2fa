# Changelog

## 1.0.2

- Lock the account after 3 wrong codes, for 15 minutes, then 30, then 60. The third wrong code returns that message, in English or Arabic, with the wait time.
- Do not spend another `api_login` token on a wrong login code. The login request already spends one, and a second spend was the generic 429.
- Write an activity line for each wrong code, each lock, a reused step, and a used backup code. The line names the staff member or client and the IP. It never includes the code or the secret.

## 1.0.1

- Register `manage_settings` so FOSSBilling 0.8.9 shows the settings page, and require the manage permission before settings are returned.
- Keep the login code field hidden until the module returns 2001, 2002, or 2003. A wrong password leaves it hidden. The staff and client login forms do not show a button that reveals it.
- Refuse a staff member resetting their own 2FA. Log the acting admin and email the affected account from the company email address.
- Reject a reused authenticator step. Tell the user to wait for the next code, and do not count that reuse toward the lock.
- Keep the failed-attempt counter when locking. Escalate the lock from 15 to 30 to 60 minutes, and count failed codes on the existing per-IP `api_login` limit.
- Add `assertAdminApiAllowed` for a before-admin-API event. FOSSBilling 0.8.9 does not fire that event.
- State that this release is for FOSSBilling 0.8.x and not 2.x.
- Ship `icon.svg` at the module root and point `icon_url` at it. The grey `assets/icon.svg` placeholder stays out of the archive.
- `php bin/package.php` builds `tajhost2fa-<version>.zip` with the module files at the archive root and no wrapping folder.

## 1.0.0

- First release.
