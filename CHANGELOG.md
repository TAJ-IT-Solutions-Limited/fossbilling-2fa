# Changelog

## 1.0.5

- Package metadata only: `author_url` points to the TAJHOST FOSSBilling extensions page. No code change.


## 1.0.4

- Documentation and package metadata only. Requirements: FOSSBilling 0.8.9 and PHP 8.3 (FOSSBilling 0.8.9 requires PHP 8.3). README installation names the release archive and has a changelog summary. No code change.

## 1.0.3

- Staff and client login show the two-factor code field on first load when 2FA is in use, so a normal sign-in is one `staff/login` / `client/login` POST (password + code).
- After a successful password check (with or without 2FA), reset the core `api_login` rate limiter for the client IP so the legacy two-step probe flow does not accumulate hourly tokens.
- Guest API `login_show_code` for login widgets; optional help text for accounts without 2FA.
- Error `2001` reveal path kept for cached login pages.

## 1.0.2

- Lock on every third wrong code, and also on the 10th. Failures 3, 6 and 9 lock for 15 minutes, 10 and 12 for 30, and 15, 18 and 21 for 60. A failure in between only says the code is invalid. A successful code still clears the counter.
- The Arabic lock sentence uses the six Arabic plural forms for the number of minutes, via `__pluralTrans`.
- An Arabic, Persian, Hebrew or Urdu login toast is wrapped in U+202B and U+202C. The core toast uses textContent, so it cannot take dir.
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
