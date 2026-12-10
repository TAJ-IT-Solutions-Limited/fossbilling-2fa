<?php

declare(strict_types=1);
/**
 * TAJHOST Two-Factor Authentication for FOSSBilling.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Tajhost2fa;

use FOSSBilling\InformationException;
use FOSSBilling\InjectionAwareInterface;
use FOSSBilling\Interfaces\WidgetProviderInterface;

class Service implements InjectionAwareInterface, WidgetProviderInterface
{
    public const TABLE = 'tajhost2fa';

    public const TYPE_ADMIN = 'admin';
    public const TYPE_CLIENT = 'client';

    /** Error codes returned to the login form. The login widget JS reacts to these. */
    public const ERR_CODE_REQUIRED = 2001;
    public const ERR_CODE_INVALID = 2002;
    public const ERR_LOCKED = 2003;

    /** Name of the form field carrying the 2FA code on the login forms. */
    public const FIELD = 'tajhost2fa_code';

    public const DIGITS = 6;
    public const PERIOD = 30;
    public const WINDOW = 1; // accept +/- 1 time step (30s) of clock drift

    public const MAX_FAILED_ATTEMPTS = 3;
    public const LOCK_MINUTES = 15;

    public const BACKUP_CODE_COUNT = 10;

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            // Every staff member must be able to enrol their own account.
            'can_always_access' => true,
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Manage two-factor authentication'),
                'description' => __trans('Allows the staff member to view 2FA status and reset 2FA for other staff members and clients.'),
            ],
            // Empty so FOSSBilling 0.8.9 registers the settings page. A missing key is a 403.
            'manage_settings' => [],
        ];
    }

    /* ------------------------------------------------------------------
     * Lifecycle
     * ------------------------------------------------------------------ */

    public function install(): bool
    {
        $this->di['db']->exec('
            CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                `id` bigint(20) NOT NULL AUTO_INCREMENT,
                `user_type` varchar(10) NOT NULL,
                `user_id` bigint(20) NOT NULL,
                `secret` text NULL,
                `pending_secret` text NULL,
                `enabled` tinyint(1) NOT NULL DEFAULT 0,
                `backup_codes` text NULL,
                `last_step` bigint(20) NOT NULL DEFAULT 0,
                `failed_attempts` int(11) NOT NULL DEFAULT 0,
                `locked_until` datetime NULL,
                `enabled_at` datetime NULL,
                `last_used_at` datetime NULL,
                `created_at` datetime NULL,
                `updated_at` datetime NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `user` (`user_type`, `user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;');

        return true;
    }

    public function uninstall(): bool
    {
        $this->di['db']->exec('DROP TABLE IF EXISTS `' . self::TABLE . '`');

        return true;
    }

    /* ------------------------------------------------------------------
     * Widgets (login form field, enforcement banner, dashboard card)
     * ------------------------------------------------------------------ */

    /**
     * Show the 2FA code field on login from the first paint (one POST), not only after error 2001.
     */
    public function loginFormShowsCodeField(string $type): bool
    {
        if ($type === self::TYPE_ADMIN) {
            $settings = $this->getSettings();
            if ($settings['enforce_admin']) {
                return true;
            }

            return $this->countEnabledUsers($type) > 0;
        }
        if ($type === self::TYPE_CLIENT) {
            if (!$this->getSettings()['allow_clients']) {
                return false;
            }

            return $this->countEnabledUsers($type) > 0;
        }

        return false;
    }

    private function countEnabledUsers(string $type): int
    {
        if (!isset($this->di['db']) || !is_object($this->di['db'])) {
            return 0;
        }

        $row = $this->di['db']->getRow(
            'SELECT COUNT(*) AS c FROM `' . self::TABLE . '` WHERE user_type = :t AND enabled = 1',
            ['t' => $type]
        );

        return (int) ($row['c'] ?? 0);
    }

    public function getWidgets(): array
    {
        return [
            ['slot' => 'admin.staff.login.form.after', 'template' => 'mod_tajhost2fa_login'],
            ['slot' => 'client.page.login.form.after', 'template' => 'mod_tajhost2fa_login'],
            ['slot' => 'admin.theme.content.before', 'template' => 'mod_tajhost2fa_notice', 'priority' => 1],
            ['slot' => 'client.index.dashboard.client.before', 'template' => 'mod_tajhost2fa_notice'],
        ];
    }

    /* ------------------------------------------------------------------
     * Configuration
     * ------------------------------------------------------------------ */

    public function getSettings(): array
    {
        $config = $this->di['mod_config']('tajhost2fa') ?: [];

        return [
            'enforce_admin' => $this->bool($config['enforce_admin'] ?? true),
            'allow_clients' => $this->bool($config['allow_clients'] ?? true),
            'issuer' => trim((string) ($config['issuer'] ?? '')) ?: $this->getCompanyName(),
        ];
    }

    private function bool(mixed $v): bool
    {
        return in_array($v, [true, 1, '1', 'on', 'true', 'yes'], true);
    }

    private function getCompanyName(): string
    {
        try {
            $name = $this->di['mod_service']('system')->getParamValue('company_name');
        } catch (\Throwable) {
            $name = null;
        }

        return $name ? (string) $name : 'FOSSBilling';
    }

    private function systemEmail(): ?string
    {
        try {
            $email = $this->di['mod_service']('system')->getParamValue('company_email');
        } catch (\Throwable) {
            return null;
        }
        $email = trim((string) $email);

        return str_contains($email, '@') ? $email : null;
    }

    /* ------------------------------------------------------------------
     * Event hooks
     * ------------------------------------------------------------------ */

    /**
     * Fired after the staff password was verified, before the session is created.
     * Throwing here aborts the login.
     */
    public static function onAfterAdminLogin(\Box_Event $event): void
    {
        $params = $event->getParameters();
        $service = $event->getDi()['mod_service']('tajhost2fa');
        $service->verifyLogin(self::TYPE_ADMIN, (int) $params['id']);
    }

    /**
     * Fired after the client password was verified, before the session is created.
     */
    public static function onAfterClientLogin(\Box_Event $event): void
    {
        $params = $event->getParameters();
        $service = $event->getDi()['mod_service']('tajhost2fa');
        $service->verifyLogin(self::TYPE_CLIENT, (int) $params['id']);
    }

    public static function onAfterAdminStaffDelete(\Box_Event $event): void
    {
        $params = $event->getParameters();
        if (isset($params['id'])) {
            $event->getDi()['mod_service']('tajhost2fa')->deleteRecord(self::TYPE_ADMIN, (int) $params['id']);
        }
    }

    public static function onAfterAdminClientDelete(\Box_Event $event): void
    {
        $params = $event->getParameters();
        if (isset($params['id'])) {
            $event->getDi()['mod_service']('tajhost2fa')->deleteRecord(self::TYPE_CLIENT, (int) $params['id']);
        }
    }

    /* ------------------------------------------------------------------
     * Login verification
     * ------------------------------------------------------------------ */

    public function verifyLogin(string $type, int $userId): void
    {
        $this->applyPageLocale();
        $record = $this->getRecord($type, $userId);
        if (!$record || !(int) $record['enabled']) {
            $this->resetApiLoginRateLimitForCurrentIp();

            return; // 2FA not enabled for this account
        }

        if ($type === self::TYPE_CLIENT && !$this->getSettings()['allow_clients']) {
            // Client 2FA switched off globally: do not lock existing users out.
            $this->resetApiLoginRateLimitForCurrentIp();

            return;
        }

        $this->assertNotLocked($record);

        $code = $this->getSubmittedCode();
        if ($code === '') {
            throw new InformationException('Enter the 6-digit code from your authenticator app, or one of your backup codes.', null, self::ERR_CODE_REQUIRED);
        }

        try {
            if ($this->checkCode($record, $code)) {
                $this->resetApiLoginRateLimitForCurrentIp();

                return;
            }
        } catch (InformationException $error) {
            $this->logLine('2FA: reused code for ' . $this->who($record) . ' from ' . $this->clientIp());
            throw $error;
        }

        $minutes = $this->registerFailure($record);
        if ($minutes > 0) {
            throw new InformationException($this->lockMessage($minutes), null, self::ERR_LOCKED);
        }

        throw new InformationException('Invalid two-factor authentication code.', null, self::ERR_CODE_INVALID);
    }

    /**
     * Read the submitted 2FA code from the current request (form or JSON body).
     */
    public function getSubmittedCode(): string
    {
        $request = $this->di['request'];
        $code = $request->request->get(self::FIELD);

        if ($code === null) {
            $content = $request->getContent();
            if (is_string($content) && $content !== '') {
                $json = json_decode($content, true);
                if (is_array($json) && isset($json[self::FIELD]) && is_scalar($json[self::FIELD])) {
                    $code = $json[self::FIELD];
                }
            }
        }

        return is_scalar($code) ? trim((string) $code) : '';
    }

    /**
     * Validates a TOTP or a backup code against a record and consumes it.
     */
    public function checkCode(array $record, string $code): bool
    {
        $secret = $this->decryptSecret($record['secret']);
        if ($secret === null) {
            return false;
        }

        $normalized = preg_replace('/\s+/', '', $code);

        if (preg_match('/^\d{' . self::DIGITS . '}$/', (string) $normalized)) {
            $step = Totp::verify($secret, (string) $normalized, (int) $record['last_step'], self::WINDOW, self::PERIOD, self::DIGITS);
            if ($step !== null) {
                $changed = (int) $this->di['db']->exec(
                    'UPDATE `' . self::TABLE . '` SET last_step = :step, failed_attempts = 0, locked_until = NULL, last_used_at = :now, updated_at = :now WHERE id = :id AND (last_step IS NULL OR last_step < :step)',
                    ['step' => $step, 'now' => $this->now(), 'id' => $record['id']]
                );

                return $changed === 1;
            }
            $seen = Totp::matchedStep($secret, (string) $normalized, self::WINDOW, self::PERIOD, self::DIGITS);
            if ($seen !== null && $seen <= (int) $record['last_step']) {
                throw new InformationException('This code was already used. Wait for the next code.');
            }

            return false;
        }

        // Backup code
        $backup = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
        if (strlen($backup) !== 10) {
            return false;
        }

        $hashes = json_decode((string) $record['backup_codes'], true) ?: [];
        foreach ($hashes as $i => $hash) {
            if (password_verify($backup, (string) $hash)) {
                unset($hashes[$i]);
                $changed = (int) $this->di['db']->exec(
                    'UPDATE `' . self::TABLE . '` SET backup_codes = :codes, failed_attempts = 0, locked_until = NULL, last_used_at = :now, updated_at = :now WHERE id = :id AND backup_codes = :previous',
                    [
                        'codes' => json_encode(array_values($hashes)),
                        'previous' => (string) $record['backup_codes'],
                        'now' => $this->now(),
                        'id' => $record['id'],
                    ]
                );
                if ($changed !== 1) {
                    return false;
                }
                $this->logLine(sprintf('2FA: backup code used by %s; %d left', $this->roleId($record), count($hashes)));

                return true;
            }
        }

        return false;
    }

    private function assertNotLocked(array $record): void
    {
        if (!empty($record['locked_until']) && strtotime((string) $record['locked_until']) > time()) {
            $minutes = (int) ceil((strtotime((string) $record['locked_until']) - time()) / 60);

            throw new InformationException($this->lockMessage($minutes), null, self::ERR_LOCKED);
        }
    }

    private function registerFailure(array $record): int
    {
        $failed = (int) $record['failed_attempts'] + 1;
        $minutes = $this->lockMinutes($failed);
        $lockedUntil = $minutes > 0 ? date('Y-m-d H:i:s', time() + $minutes * 60) : null;
        $ip = $this->clientIp();
        $this->logLine('2FA: wrong code for ' . $this->who($record) . ' from ' . $ip);
        if ($minutes > 0) {
            $this->logLine(sprintf('2FA: %s locked for %d minutes after %d wrong codes from %s', $this->roleId($record), $minutes, $failed, $ip));
        }

        $this->di['db']->exec(
            'UPDATE `' . self::TABLE . '` SET failed_attempts = :f, locked_until = :l, updated_at = :now WHERE id = :id',
            ['f' => $failed, 'l' => $lockedUntil, 'now' => $this->now(), 'id' => $record['id']]
        );

        return $minutes;
    }

    /**
     * FOSSBilling 0.8.9 Box_Translate::__pluralTrans, which calls _ngettext.
     * A remaining lock is at least one minute, so the zero form is not shown.
     */
    private function lockMessage(int $minutes): string
    {
        if ($minutes < 1) {
            $minutes = 1;
        }

        return __pluralTrans(
            'Too many wrong codes. Try again in :min minute.',
            'Too many wrong codes. Try again in :min minutes.',
            $minutes,
            [':min' => $minutes]
        );
    }

    /**
     * Lock on every third failure, and also on the 10th. The counter stays.
     * Below 10 the lock is 15 minutes, 10 to 14 is 30, and 15 and above is 60.
     */
    private function lockMinutes(int $failed): int
    {
        $locks = ($failed >= 3 && $failed % 3 === 0) || $failed === 10;
        if (!$locks) {
            return 0;
        }
        if ($failed >= 15) {
            return 60;
        }
        if ($failed >= 10) {
            return 30;
        }

        return self::LOCK_MINUTES;
    }

    /**
     * Setup still spends one api_login token. A wrong login code must not:
     * guest staff_login and client_login already spend one, and a second spend
     * can throw the generic 429 before this module records its own lock.
     */
    private function consumeIpLimit(): void
    {
        if (!isset($this->di['rate_limiter'])) {
            return;
        }
        $this->di['rate_limiter']->consumeOrThrow('api_login', $this->clientIp());
    }

    /**
     * Successful password verification (with or without 2FA) should not leave probe consumes on api_login.
     */
    public function resetApiLoginRateLimitForCurrentIp(): void
    {
        if (!isset($this->di['rate_limiter']) || !is_object($this->di['rate_limiter'])) {
            return;
        }
        if (!method_exists($this->di['rate_limiter'], 'resetIp')) {
            return;
        }
        $this->di['rate_limiter']->resetIp($this->clientIp(), 'api_login');
    }

    /**
     * The login page is translated from the cookie or Accept-Language.
     * The guest login POST is a separate request, and its detected locale can
     * stay the default while that page is already Arabic. The form sends the
     * page locale so this exception is translated in the same language.
     */
    private function applyPageLocale(): void
    {
        $locale = $this->submittedLocale();
        if (preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale) !== 1) {
            return;
        }
        if (class_exists(\FOSSBilling\i18n::class) && !in_array($locale, \FOSSBilling\i18n::getLocales(), true)) {
            return;
        }
        if (!isset($this->di['translate']) || !is_callable($this->di['translate'])) {
            return;
        }
        $translator = ($this->di['translate'])();
        if (!is_object($translator) || !method_exists($translator, 'setLocale') || !method_exists($translator, 'setup')) {
            return;
        }
        $translator->setLocale($locale);
        $translator->setup();
    }

    private function submittedLocale(): string
    {
        if (!isset($this->di['request']) || !is_object($this->di['request'])) {
            return '';
        }
        $request = $this->di['request'];
        $value = null;
        if (isset($request->request) && is_object($request->request) && method_exists($request->request, 'get')) {
            $value = $request->request->get('tajhost2fa_locale');
        }
        if (!is_string($value) || $value === '') {
            $content = method_exists($request, 'getContent') ? $request->getContent() : '';
            if (is_string($content) && $content !== '') {
                $json = json_decode($content, true);
                if (is_array($json) && isset($json['tajhost2fa_locale']) && is_scalar($json['tajhost2fa_locale'])) {
                    $value = (string) $json['tajhost2fa_locale'];
                }
            }
        }

        return is_string($value) ? trim($value) : '';
    }

    private function clientIp(): string
    {
        $ip = '0.0.0.0';
        if (isset($this->di['request']) && is_object($this->di['request']) && method_exists($this->di['request'], 'getClientIp')) {
            $ip = trim((string) $this->di['request']->getClientIp());
        } elseif (!empty($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])) {
            $ip = $_SERVER['REMOTE_ADDR'];
        }
        if ($ip === '') {
            $ip = '0.0.0.0';
        }

        return $ip;
    }

    private function logLine(string $message): void
    {
        if (isset($this->di['logger']) && is_object($this->di['logger']) && method_exists($this->di['logger'], 'info')) {
            $this->di['logger']->info($message);
        }
    }

    private function roleId(array $record): string
    {
        $id = (int) $record['user_id'];
        if (($record['user_type'] ?? '') === self::TYPE_CLIENT) {
            return 'client #' . $id;
        }

        return 'staff ' . $id;
    }

    private function who(array $record): string
    {
        if (($record['user_type'] ?? '') === self::TYPE_CLIENT) {
            return $this->roleId($record);
        }
        $name = $this->staffName((int) $record['user_id']);
        if ($name === '') {
            return $this->roleId($record);
        }

        return $this->roleId($record) . ' (' . $name . ')';
    }

    private function staffName(int $id): string
    {
        if (!isset($this->di['db']) || !is_object($this->di['db']) || !method_exists($this->di['db'], 'getRow')) {
            return '';
        }
        $row = $this->di['db']->getRow('SELECT name FROM admin WHERE id = :id', ['id' => $id]);
        if (!is_array($row)) {
            return '';
        }

        return trim(str_replace(["\r", "\n"], ' ', (string) ($row['name'] ?? '')));
    }

    /* ------------------------------------------------------------------
     * Enrolment
     * ------------------------------------------------------------------ */

    public function getStatus(string $type, int $userId): array
    {
        $record = $this->getRecord($type, $userId);
        $settings = $this->getSettings();

        return [
            'enabled' => $record && (int) $record['enabled'] === 1,
            'enabled_at' => $record['enabled_at'] ?? null,
            'last_used_at' => $record['last_used_at'] ?? null,
            'backup_codes_left' => $record ? count(json_decode((string) $record['backup_codes'], true) ?: []) : 0,
            'required' => $type === self::TYPE_ADMIN && $settings['enforce_admin'],
            'available' => $type === self::TYPE_ADMIN || $settings['allow_clients'],
        ];
    }

    /**
     * Starts enrolment: generates a new pending secret and returns the provisioning data.
     */
    public function startSetup(string $type, int $userId, string $accountLabel): array
    {
        $this->assertAvailable($type);

        $record = $this->getRecord($type, $userId);
        if ($record && (int) $record['enabled']) {
            throw new InformationException('Two-factor authentication is already enabled. Disable it first to set up a new device.');
        }

        $secret = Totp::generateSecret();
        $encrypted = $this->di['crypt']->encrypt($secret);

        if ($record) {
            $this->di['db']->exec(
                'UPDATE `' . self::TABLE . '` SET pending_secret = :s, updated_at = :now WHERE id = :id',
                ['s' => $encrypted, 'now' => $this->now(), 'id' => $record['id']]
            );
        } else {
            $this->di['db']->exec(
                'INSERT INTO `' . self::TABLE . '` (user_type, user_id, pending_secret, enabled, created_at, updated_at) VALUES (:t, :u, :s, 0, :now, :now)',
                ['t' => $type, 'u' => $userId, 's' => $encrypted, 'now' => $this->now()]
            );
        }

        $issuer = $this->getSettings()['issuer'];

        return [
            'secret' => $secret,
            'secret_formatted' => trim(chunk_split($secret, 4, ' ')),
            'otpauth_uri' => Totp::provisioningUri($secret, $accountLabel, $issuer, self::DIGITS, self::PERIOD),
            'issuer' => $issuer,
            'account' => $accountLabel,
        ];
    }

    /**
     * Confirms enrolment with a code from the app. Returns the plain backup codes (shown once).
     */
    public function confirmSetup(string $type, int $userId, string $code): array
    {
        $this->consumeIpLimit();
        $this->assertAvailable($type);

        $record = $this->getRecord($type, $userId);
        if (!$record || empty($record['pending_secret'])) {
            throw new InformationException('Start the setup first.');
        }
        if ((int) $record['enabled']) {
            throw new InformationException('Two-factor authentication is already enabled.');
        }

        $secret = $this->decryptSecret($record['pending_secret']);
        $code = (string) preg_replace('/\s+/', '', $code);
        $step = $secret ? Totp::verify($secret, $code, (int) ($record['last_step'] ?? 0), self::WINDOW, self::PERIOD, self::DIGITS) : null;
        if ($step === null) {
            $this->registerFailure($record);
            $seen = $secret ? Totp::matchedStep($secret, $code, self::WINDOW, self::PERIOD, self::DIGITS) : null;
            if ($seen !== null && $seen <= (int) ($record['last_step'] ?? 0)) {
                throw new InformationException('This code was already used. Wait for the next code.');
            }
            throw new InformationException('The code is not valid. Check that the time on your phone is correct and try again.');
        }

        [$plain, $hashes] = $this->generateBackupCodes();

        $this->di['db']->exec(
            'UPDATE `' . self::TABLE . '` SET secret = pending_secret, pending_secret = NULL, enabled = 1, backup_codes = :codes,
                last_step = :step, failed_attempts = 0, locked_until = NULL, enabled_at = :now, updated_at = :now WHERE id = :id',
            ['codes' => json_encode($hashes), 'step' => $step, 'now' => $this->now(), 'id' => $record['id']]
        );

        $this->di['logger']->info(sprintf('2FA enabled for %s #%d', $type, $userId));

        return $plain;
    }

    /**
     * Disables 2FA for the current user. Requires a valid code (TOTP or backup).
     */
    public function disableWithCode(string $type, int $userId, string $code): bool
    {
        $record = $this->requireEnabled($type, $userId);

        if ($type === self::TYPE_ADMIN && $this->getSettings()['enforce_admin']) {
            throw new InformationException('Two-factor authentication is mandatory for staff accounts and cannot be disabled.');
        }

        $this->assertNotLocked($record);
        if (!$this->checkCode($record, $code)) {
            $this->registerFailure($record);

            throw new InformationException('Invalid two-factor authentication code.');
        }

        $this->deleteRecord($type, $userId);
        $this->di['logger']->info(sprintf('2FA disabled by %s #%d', $type, $userId));

        return true;
    }

    /**
     * Replaces the backup codes. Requires a valid TOTP code.
     */
    public function regenerateBackupCodes(string $type, int $userId, string $code): array
    {
        $record = $this->requireEnabled($type, $userId);
        $this->assertNotLocked($record);

        if (!preg_match('/^\d{' . self::DIGITS . '}$/', (string) preg_replace('/\s+/', '', $code)) || !$this->checkCode($record, $code)) {
            $this->registerFailure($record);

            throw new InformationException('Enter a valid code from your authenticator app.');
        }

        [$plain, $hashes] = $this->generateBackupCodes();
        $this->di['db']->exec(
            'UPDATE `' . self::TABLE . '` SET backup_codes = :codes, updated_at = :now WHERE id = :id',
            ['codes' => json_encode($hashes), 'now' => $this->now(), 'id' => $record['id']]
        );

        return $plain;
    }

    /**
     * Admin action: removes 2FA from an account (e.g. the user lost their phone).
     */
    public function resetFor(string $type, int $userId, ?int $actingAdminId = null): bool
    {
        if (!in_array($type, [self::TYPE_ADMIN, self::TYPE_CLIENT], true) || $userId < 1) {
            throw new InformationException('Unknown account.');
        }
        if ($type === self::TYPE_ADMIN && $actingAdminId !== null && $actingAdminId === $userId) {
            throw new InformationException('You cannot reset your own two-factor authentication.');
        }
        if ($type === self::TYPE_ADMIN && $actingAdminId !== null && $this->adminOutranks($actingAdminId, $userId)) {
            throw new InformationException('You cannot reset two-factor authentication for a higher-rank or super administrator.');
        }

        $this->deleteRecord($type, $userId);
        $this->di['logger']->warning(sprintf('2FA reset by admin #%d for %s #%d', (int) $actingAdminId, $type, $userId));
        $this->emailReset($type, $userId);

        return true;
    }

    private function emailReset(string $type, int $userId): void
    {
        if (!isset($this->di['mod_service'])) {
            return;
        }
        $table = $type === self::TYPE_ADMIN ? 'admin' : 'client';
        $row = $this->di['db']->getRow('SELECT email FROM `' . $table . '` WHERE id = :id', ['id' => $userId]);
        $to = is_array($row) ? trim((string) ($row['email'] ?? '')) : '';
        if ($to === '' || !str_contains($to, '@')) {
            return;
        }
        $from = $this->systemEmail();
        if ($from === null) {
            $this->di['logger']->warning('2FA reset email could not be sent');

            return;
        }
        try {
            // FOSSBilling 0.8.9 Email\Service::sendMail line 434. _queue line 667 casts $from to string,
            // so null would queue an empty sender. company_email is the core company address.
            $this->di['mod_service']('email')->sendMail(
                $to,
                $from,
                __trans('Two-factor authentication was reset'),
                __trans('A staff member reset two-factor authentication on your account. Set it up again before the next sign-in.'),
                null,
                null,
                $type === self::TYPE_CLIENT ? $userId : null,
                $type === self::TYPE_ADMIN ? $userId : null
            );
        } catch (\Throwable) {
            $this->di['logger']->warning('2FA reset email could not be sent');
        }
    }

    /**
     * Dead on FOSSBilling 0.8.9. That core never fires onBeforeAdminApiCall.
     * Existing sessions are sent to setup by the admin.theme.content.before widget
     * while enforce_admin is on. 0.8.9 keeps admin sessions in PHP's session store,
     * so one staff member cannot invalidate another staff member's session from here.
     */
    public static function onBeforeAdminApiCall(\Box_Event $event): void
    {
        $params = $event->getParameters();
        $event->getDi()['mod_service']('tajhost2fa')->assertAdminApiAllowed(
            (string) ($params['module'] ?? ''),
            (string) ($params['method'] ?? '')
        );
    }

    public function assertAdminApiAllowed(string $module, string $method): void
    {
        if ($this->isLoginCall($module, $method)) {
            return;
        }
        if (!$this->getSettings()['enforce_admin']) {
            return;
        }
        if (!isset($this->di['loggedin_admin'])) {
            return;
        }
        $admin = $this->di['loggedin_admin'];
        if (!is_object($admin) || !isset($admin->id)) {
            return;
        }
        $allowed = [
            'tajhost2fa' => ['status', 'setup_start', 'setup_confirm', 'disable', 'backup_codes_regenerate'],
            'profile' => ['get', 'update', 'change_password', 'logout'],
        ];
        if (in_array($method, $allowed[$module] ?? [], true)) {
            return;
        }
        $record = $this->getRecord(self::TYPE_ADMIN, (int) $admin->id);
        if ($record && (int) $record['enabled'] === 1) {
            return;
        }

        throw new InformationException('Set up two-factor authentication before using the admin API.');
    }

    private function isLoginCall(string $module, string $method): bool
    {
        $module = strtolower($module);
        $method = strtolower($method);
        if ($module === 'guest' || $method === 'login' || $method === 'staff_login' || $method === 'client_login') {
            return true;
        }

        return false;
    }

    public function listEnabled(string $type): array
    {
        $table = $type === self::TYPE_ADMIN ? 'admin' : 'client';
        $nameSql = $type === self::TYPE_ADMIN ? 'u.name' : "CONCAT_WS(' ', u.first_name, u.last_name)";

        $rows = $this->di['db']->getAll(
            'SELECT t.user_id AS id, u.email, ' . $nameSql . ' AS name, t.enabled_at, t.last_used_at, t.backup_codes
             FROM `' . self::TABLE . '` t JOIN `' . $table . '` u ON u.id = t.user_id
             WHERE t.user_type = :t AND t.enabled = 1 ORDER BY t.enabled_at DESC',
            ['t' => $type]
        );
        foreach ($rows as $index => $row) {
            $hashes = json_decode((string) ($row['backup_codes'] ?? ''), true);
            $rows[$index]['backup_code_count'] = is_array($hashes) ? count($hashes) : 0;
            unset($rows[$index]['backup_codes']);
        }

        return $rows;
    }

    private function adminOutranks(int $actorId, int $targetId): bool
    {
        if (!isset($this->di['db']) || !is_object($this->di['db']) || !method_exists($this->di['db'], 'getAll')) {
            return false;
        }
        $groups = $this->di['db']->getAll(
            'SELECT m.admin_id, g.id, g.system_name
             FROM admin_group_member m
             JOIN admin_group g ON g.id = m.admin_group_id
             WHERE m.admin_id = :actor OR m.admin_id = :target',
            ['actor' => $actorId, 'target' => $targetId]
        );
        $tree = $this->di['db']->getAll('SELECT id, parent_id FROM admin_group', []);
        if (!is_array($groups)) {
            return false;
        }
        $targetSuper = false;
        $actorGroups = [];
        $targetGroups = [];
        $parents = [];
        foreach (is_array($tree) ? $tree : [] as $node) {
            if (is_array($node)) {
                $parents[(int) ($node['id'] ?? 0)] = (int) ($node['parent_id'] ?? 0);
            }
        }
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            $id = (int) ($group['id'] ?? 0);
            if ((string) ($group['system_name'] ?? '') === 'super_admin' && (int) ($group['admin_id'] ?? 0) === $targetId) {
                $targetSuper = true;
            }
            if ((int) ($group['admin_id'] ?? 0) === $actorId) {
                $actorGroups[] = $id;
            }
            if ((int) ($group['admin_id'] ?? 0) === $targetId) {
                $targetGroups[] = $id;
            }
        }
        if ($targetSuper) {
            return true;
        }
        $ancestors = [];
        foreach ($actorGroups as $id) {
            $guard = 0;
            $parent = $parents[$id] ?? 0;
            while ($parent > 0 && $guard < 20) {
                $ancestors[$parent] = true;
                $parent = $parents[$parent] ?? 0;
                $guard++;
            }
        }
        foreach ($targetGroups as $id) {
            if (isset($ancestors[$id])) {
                return true;
            }
        }

        return false;
    }

    public function getStaffOverview(): array
    {
        // The admin table changed across FOSSBilling versions (0.8.3 has `role`, 0.8.7+ uses `system_name`).
        $columns = array_column($this->di['db']->getAll('SHOW COLUMNS FROM `admin`'), 'Field');
        if (in_array('role', $columns, true)) {
            $extra = 'a.role';
            $where = "a.role != 'cron'";
        } elseif (in_array('system_name', $columns, true)) {
            $extra = 'NULL AS role';
            $where = "(a.system_name IS NULL OR a.system_name != 'cron')";
        } else {
            $extra = 'NULL AS role';
            $where = '1=1';
        }

        $rows = $this->di['db']->getAll(
            'SELECT a.id, a.name, a.email, a.status, ' . $extra . ', t.enabled, t.enabled_at, t.last_used_at
             FROM `admin` a LEFT JOIN `' . self::TABLE . "` t ON t.user_id = a.id AND t.user_type = 'admin'
             WHERE " . $where . ' ORDER BY a.id'
        );

        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'email' => $r['email'],
            'role' => $r['role'],
            'status' => $r['status'],
            'enabled' => (int) ($r['enabled'] ?? 0) === 1,
            'enabled_at' => $r['enabled_at'],
            'last_used_at' => $r['last_used_at'],
        ], $rows);
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    public function getRecord(string $type, int $userId): ?array
    {
        $row = $this->di['db']->getRow(
            'SELECT * FROM `' . self::TABLE . '` WHERE user_type = :t AND user_id = :u',
            ['t' => $type, 'u' => $userId]
        );

        return $row ?: null;
    }

    public function deleteRecord(string $type, int $userId): void
    {
        $this->di['db']->exec(
            'DELETE FROM `' . self::TABLE . '` WHERE user_type = :t AND user_id = :u',
            ['t' => $type, 'u' => $userId]
        );
    }

    private function requireEnabled(string $type, int $userId): array
    {
        $record = $this->getRecord($type, $userId);
        if (!$record || !(int) $record['enabled']) {
            throw new InformationException('Two-factor authentication is not enabled.');
        }

        return $record;
    }

    private function assertAvailable(string $type): void
    {
        if ($type === self::TYPE_CLIENT && !$this->getSettings()['allow_clients']) {
            throw new InformationException('Two-factor authentication is not available for client accounts.');
        }
    }

    private function decryptSecret(?string $encrypted): ?string
    {
        if ($encrypted === null || $encrypted === '') {
            return null;
        }
        $secret = $this->di['crypt']->decrypt($encrypted);

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * @return array{0: string[], 1: string[]} [plain codes for display, password hashes for storage]
     */
    private function generateBackupCodes(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I
        $plain = [];
        $hashes = [];
        for ($i = 0; $i < self::BACKUP_CODE_COUNT; ++$i) {
            $code = '';
            for ($j = 0; $j < 10; ++$j) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $plain[] = substr($code, 0, 5) . '-' . substr($code, 5);
            $hashes[] = password_hash($code, PASSWORD_DEFAULT);
        }

        return [$plain, $hashes];
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }
}
