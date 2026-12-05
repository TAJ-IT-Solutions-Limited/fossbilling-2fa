<?php

declare(strict_types=1);

use Box\Mod\Tajhost2fa\Api\Admin;
use Box\Mod\Tajhost2fa\Service;
use Box\Mod\Tajhost2fa\Totp;
use FOSSBilling\InformationException;
use PHPUnit\Framework\TestCase;

final class ServiceTest extends TestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    protected function setUp(): void
    {
        $GLOBALS['tajhost2fa_locale'] = 'en_US';
    }

    public function testManageSettingsIsRegistered(): void
    {
        $permissions = (new Service())->getModulePermissions();

        $this->assertArrayHasKey('manage_settings', $permissions);
        $this->assertSame([], $permissions['manage_settings']);
    }

    public function testSettingsRequiresManagePermission(): void
    {
        $service = $this->service();
        $api = new Admin();
        $api->service = $service;

        $api->settings();

        $this->assertSame([['tajhost2fa', 'manage']], $api->checks);
    }

    public function testCheckCodeAcceptsANewerStep(): void
    {
        $now = time();
        $step = intdiv($now, 30);
        $code = Totp::codeAt(self::SECRET, $step);
        [$service, $db] = $this->pair();
        $record = $this->record($step - 2, date('Y-m-d H:i:s', $now - 120));

        $this->assertTrue($service->checkCode($record, $code));
        $this->assertSame($step, $db->execs[0][1]['step']);
        $this->assertStringContainsString('last_step < :step', $db->execs[0][0]);
    }

    public function testTheSameCodeCannotBeAcceptedTwice(): void
    {
        $now = time();
        $step = intdiv($now, 30);
        $code = Totp::codeAt(self::SECRET, $step);
        [$service, $db] = $this->pair();
        $db->affectedQueue = [1, 0];
        $record = $this->record($step - 2, date('Y-m-d H:i:s', $now - 120));

        $this->assertTrue($service->checkCode($record, $code));
        $this->assertFalse($service->checkCode($record, $code));
    }

    public function testReplayedCodeDoesNotAdvanceTheLock(): void
    {
        $now = time();
        $step = intdiv($now, 30);
        $code = Totp::codeAt(self::SECRET, $step);
        [$service, $db, $log] = $this->pair();
        $db->row = $this->record($step, date('Y-m-d H:i:s', $now - 10));
        $service->getDi()['request'] = new FakeRequest($code);

        try {
            $service->verifyLogin(Service::TYPE_ADMIN, 4);
            $this->fail('A reused code must be refused.');
        } catch (InformationException $e) {
            $this->assertSame('This code was already used. Wait for the next code.', $e->getMessage());
        }
        $this->assertSame([], $db->execs);
        $this->assertCount(1, $log->lines);
        $this->assertStringContainsString('2FA: reused code for staff 4', $log->lines[0]);
        $this->assertStringNotContainsString($code, implode("\n", $log->lines));
    }

    public function testBackupCodeIsConsumed(): void
    {
        [$service, $db] = $this->pair();
        $record = $this->record(1, null);
        $record['backup_codes'] = json_encode([password_hash('ABCDEFGHJK', PASSWORD_DEFAULT)]);

        $this->assertTrue($service->checkCode($record, 'ABCDEFGHJK'));
        $this->assertSame([], json_decode($db->execs[0][1]['codes'], true));
        $this->assertFalse($service->checkCode($record, 'ZZZZZZZZZZ'));
    }

    public function testAdminCannotResetOwnAccount(): void
    {
        [$service, $db] = $this->pair();

        try {
            $service->resetFor(Service::TYPE_ADMIN, 4, 4);
            $this->fail('A self reset must be refused.');
        } catch (InformationException $e) {
            $this->assertStringContainsString('cannot reset your own', $e->getMessage());
        }
        $this->assertSame([], $db->execs);
    }

    public function testResetLogsTheActingAdminAndEmailsTheUser(): void
    {
        [$service, $db, $log, $mail] = $this->pair(true);
        $db->row = ['email' => 'staff@example.com'];

        $this->assertTrue($service->resetFor(Service::TYPE_ADMIN, 4, 9));

        $this->assertStringContainsString('admin #9', $log->lines[0]);
        $this->assertStringContainsString('admin #4', $log->lines[0]);
        $this->assertSame('staff@example.com', $mail->sent[0][0]);
        $this->assertSame('billing@example.com', $mail->sent[0][1]);
        $this->assertNotSame('', $mail->sent[0][1]);
    }

    public function testResetSucceedsWhenMailThrows(): void
    {
        [$service, $db, $log, $mail] = $this->pair(true);
        $db->row = ['email' => 'staff@example.com'];
        $mail->throw = true;

        $this->assertTrue($service->resetFor(Service::TYPE_ADMIN, 4, 9));
        $this->assertStringContainsString('DELETE FROM', $db->execs[0][0]);
        $this->assertContains('2FA reset email could not be sent', $log->lines);
    }

    public function testLockEscalatesAndKeepsTheCounter(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        [$service, $db, $log, , $limit] = $this->pair(false, true);

        $this->failTimes($service, 2);
        $this->assertSame(3, $db->execs[0][1]['f']);
        $this->assertEqualsWithDelta(time() + 15 * 60, strtotime((string) $db->execs[0][1]['l']), 5);

        $this->failTimes($service, 9);
        $this->assertSame(10, $db->execs[1][1]['f']);
        $this->assertEqualsWithDelta(time() + 30 * 60, strtotime((string) $db->execs[1][1]['l']), 5);

        $this->failTimes($service, 14);
        $this->assertSame(15, $db->execs[2][1]['f']);
        $this->assertEqualsWithDelta(time() + 60 * 60, strtotime((string) $db->execs[2][1]['l']), 5);
        $this->assertSame([], $limit->calls);
        $this->assertStringContainsString('locked for 15 minutes after 3 wrong codes', implode("\n", $log->lines));
        $this->assertStringContainsString('locked for 30 minutes after 10 wrong codes', implode("\n", $log->lines));
        $this->assertStringContainsString('locked for 60 minutes after 15 wrong codes', implode("\n", $log->lines));
    }

    public function testEveryThirdFailureLocksAndASuccessStartsAgain(): void
    {
        [$service, $db, $log] = $this->pair();
        $minutes = [
            3 => 15, 6 => 15, 9 => 15,
            10 => 30, 12 => 30,
            15 => 60, 18 => 60, 21 => 60,
        ];
        for ($n = 1; $n <= 21; $n++) {
            $db->execs = [];
            $this->failTimes($service, $n - 1);
            $saved = $db->execs[0][1];
            $this->assertSame($n, $saved['f'], 'failure ' . $n);
            if (isset($minutes[$n])) {
                $this->assertEqualsWithDelta(time() + $minutes[$n] * 60, strtotime((string) $saved['l']), 5, 'failure ' . $n);
            } else {
                $this->assertNull($saved['l'], 'failure ' . $n . ' must not lock');
            }
        }
        $text = implode("\n", $log->lines);
        $this->assertSame(21, substr_count($text, '2FA: wrong code for staff 8'));
        $this->assertSame(8, substr_count($text, 'locked for'));

        $now = time();
        $step = intdiv($now, 30);
        $code = Totp::codeAt(self::SECRET, $step);
        $db->execs = [];
        $record = $this->record($step - 2, date('Y-m-d H:i:s', $now - 120));
        $record['failed_attempts'] = 5;
        $this->assertTrue($service->checkCode($record, $code));
        $this->assertStringContainsString('failed_attempts = 0', $db->execs[0][0]);

        $db->execs = [];
        $this->failTimes($service, 0);
        $this->assertNull($db->execs[0][1]['l']);
        $db->execs = [];
        $this->failTimes($service, 1);
        $this->assertNull($db->execs[0][1]['l']);
        $db->execs = [];
        $this->failTimes($service, 2);
        $this->assertSame(3, $db->execs[0][1]['f']);
        $this->assertEqualsWithDelta(time() + 15 * 60, strtotime((string) $db->execs[0][1]['l']), 5);
    }

    public function testWrongCodeLogsTheRequestAddressAndDoesNotSpendApiLogin(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.8';
        [$service, , $log, , $limit] = $this->pair(false, true);
        $service->getDi()['request'] = new FakeRequest('000000', '198.51.100.20');

        $this->failTimes($service, 0);

        $this->assertSame([], $limit->calls);
        $this->assertStringContainsString('from 198.51.100.20', $log->lines[0]);
        $this->assertStringNotContainsString('000000', implode("\n", $log->lines));
    }

    public function testThreeWrongCodesReturnTheModuleLock(): void
    {
        [$service, $db, $log, , $limit] = $this->pair(false, true);
        $db->names = [1 => "Simon Balol"];
        $db->row = $this->record(1, null);
        $db->row['user_id'] = 1;
        $service->getDi()['request'] = new FakeRequest('000000', '203.0.113.9');

        $seen = [];
        foreach ([0, 1, 2] as $already) {
            $db->row['failed_attempts'] = $already;
            try {
                $service->verifyLogin(Service::TYPE_ADMIN, 1);
                $this->fail('A wrong code must be refused.');
            } catch (InformationException $e) {
                $seen[] = [$e->getCode(), $e->getMessage()];
            }
        }

        $this->assertSame(Service::ERR_CODE_INVALID, $seen[0][0]);
        $this->assertSame(Service::ERR_CODE_INVALID, $seen[1][0]);
        $this->assertSame(Service::ERR_LOCKED, $seen[2][0]);
        $this->assertSame('Too many wrong codes. Try again in 15 minutes.', $seen[2][1]);
        $this->assertSame([], $limit->calls);
        $text = implode("\n", $log->lines);
        $this->assertSame(3, substr_count($text, '2FA: wrong code for staff 1 (Simon Balol) from 203.0.113.9'));
        $this->assertStringContainsString('2FA: staff 1 locked for 15 minutes after 3 wrong codes from 203.0.113.9', $text);
        $this->assertStringNotContainsString('000000', $text);
    }

    public function testClientWrongCodeAndBackupCodeAreLogged(): void
    {
        [$service, $db, $log] = $this->pair();
        $record = $this->record(1, null);
        $record['user_type'] = 'client';
        $record['user_id'] = 12;
        $record['backup_codes'] = json_encode([password_hash('ABCDEFGHJK', PASSWORD_DEFAULT)]);
        $db->row = $record;
        $service->getDi()['request'] = new FakeRequest('000000', '203.0.113.9');

        try {
            $service->verifyLogin(Service::TYPE_CLIENT, 12);
            $this->fail('A wrong code must be refused.');
        } catch (InformationException $e) {
            $this->assertSame(Service::ERR_CODE_INVALID, $e->getCode());
        }
        $this->assertStringContainsString('2FA: wrong code for client #12 from 203.0.113.9', implode("\n", $log->lines));

        $this->assertTrue($service->checkCode($record, 'ABCDEFGHJK'));
        $this->assertStringContainsString('2FA: backup code used by client #12; 0 left', implode("\n", $log->lines));
        $this->assertStringNotContainsString('ABCDEFGHJK', implode("\n", $log->lines));
    }

    public function testWrongCodeUsesThePageLocale(): void
    {
        [$service, $db] = $this->pair();
        $db->row = $this->record(1, null);
        $calls = new stdClass();
        $calls->locale = '';
        $calls->setup = false;
        $service->getDi()['translate'] = static function () use ($calls): object {
            return new class($calls) {
                public function __construct(private object $calls)
                {
                }

                public function setLocale(string $locale): void
                {
                    $this->calls->locale = $locale;
                    $GLOBALS['tajhost2fa_locale'] = $locale;
                }

                public function setup(): void
                {
                    $this->calls->setup = true;
                }
            };
        };
        $service->getDi()['request'] = new FakeRequest('000000', '203.0.113.9', 'ar_SA');

        try {
            $service->verifyLogin(Service::TYPE_ADMIN, 4);
            $this->fail('A wrong code must be refused.');
        } catch (InformationException) {
        }

        $this->assertSame('ar_SA', $calls->locale);
        $this->assertTrue($calls->setup);
    }

    public function testLockSentenceUsesEnglishAndArabicPlurals(): void
    {
        [$service, $db] = $this->pair();
        $service->getDi()['translate'] = static function (): object {
            return new class {
                public function setLocale(string $locale): void
                {
                    $GLOBALS['tajhost2fa_locale'] = $locale;
                }

                public function setup(): void
                {
                }
            };
        };
        $prefix = 'أدخلت رمزاً خاطئاً عدة مرات. تم إيقاف تسجيل الدخول مؤقتاً، حاول مجدداً بعد ';
        $arabic = [
            1 => $prefix . 'دقيقة واحدة.',
            2 => $prefix . 'دقيقتين.',
            3 => $prefix . '3 دقائق.',
            4 => $prefix . '4 دقائق.',
            10 => $prefix . '10 دقائق.',
            11 => $prefix . '11 دقيقة.',
            15 => $prefix . '15 دقيقة.',
            30 => $prefix . '30 دقيقة.',
            60 => $prefix . '60 دقيقة.',
        ];
        foreach ($arabic as $minutes => $expected) {
            $this->assertSame($expected, $this->lockedMessage($service, $db, $minutes, 'ar_SA'), (string) $minutes);
        }
        $GLOBALS['tajhost2fa_locale'] = 'en_US';
        $this->assertSame(
            'Too many wrong codes. Try again in 1 minute.',
            $this->lockedMessage($service, $db, 1, '')
        );
        $this->assertSame(
            'Too many wrong codes. Try again in 15 minutes.',
            $this->lockedMessage($service, $db, 15, '')
        );
    }

    private function lockedMessage(Service $service, FakeDb $db, int $minutes, string $locale): string
    {
        $db->row = $this->record(1, null);
        $db->row['locked_until'] = date('Y-m-d H:i:s', time() + $minutes * 60 - 5);
        $service->getDi()['request'] = new FakeRequest('', '203.0.113.9', $locale);
        try {
            $service->verifyLogin(Service::TYPE_ADMIN, 4);
        } catch (InformationException $e) {
            return $e->getMessage();
        }
        $this->fail('A current lock must be refused.');
    }

    public function testArabicCatalogueHasTheLockMessage(): void
    {
        $po = (string) file_get_contents(dirname(__DIR__) . '/docs/locale/ar_SA.po');
        $this->assertStringContainsString('msgid_plural "Too many wrong codes. Try again in :min minutes."', $po);
        $this->assertStringContainsString('msgstr[3] "أدخلت رمزاً خاطئاً عدة مرات. تم إيقاف تسجيل الدخول مؤقتاً، حاول مجدداً بعد :min دقائق."', $po);
    }

    public function testUnenrolledAdminIsRefusedExceptSetupProfileAndLogout(): void
    {
        [$service] = $this->pair();
        $service->getDi()['loggedin_admin'] = (object) ['id' => 8];

        $service->assertAdminApiAllowed('profile', 'logout');
        $service->assertAdminApiAllowed('tajhost2fa', 'setup_start');

        try {
            $service->assertAdminApiAllowed('staff', 'get');
            $this->fail('An admin without 2FA must be refused.');
        } catch (InformationException $e) {
            $this->assertStringContainsString('Set up two-factor', $e->getMessage());
        }

        $service->getDi()['db']->row = ['enabled' => 1, 'id' => 1];
        $service->assertAdminApiAllowed('staff', 'get');
    }

    public function testLoginAndAnonymousCallsAreNotRefused(): void
    {
        [$service] = $this->pair();
        $service->assertAdminApiAllowed('staff', 'get');

        $service->getDi()['loggedin_admin'] = (object) ['id' => 8];
        $service->assertAdminApiAllowed('guest', 'login');
        $service->assertAdminApiAllowed('staff', 'login');
    }

    public function testBeforeAdminApiHookUsesTheGuard(): void
    {
        [$service, , , , , $di] = $this->pair();
        $di['loggedin_admin'] = (object) ['id' => 8];
        $di['mod_service'] = static fn (string $name): Service => $service;

        $this->expectException(InformationException::class);
        Service::onBeforeAdminApiCall(new Box_Event(['module' => 'staff', 'method' => 'get'], $di));
    }

    private function failTimes(Service $service, int $alreadyFailed): void
    {
        $method = new ReflectionMethod(Service::class, 'registerFailure');
        $method->invoke($service, ['id' => 3, 'user_type' => 'admin', 'user_id' => 8, 'failed_attempts' => $alreadyFailed]);
    }

    private function record(int $step, ?string $lastUsed): array
    {
        return [
            'id' => 7,
            'user_type' => 'admin',
            'user_id' => 4,
            'secret' => self::SECRET,
            'last_step' => $step,
            'last_used_at' => $lastUsed,
            'backup_codes' => '[]',
            'enabled' => 1,
            'failed_attempts' => 0,
        ];
    }

    private function service(): Service
    {
        return $this->pair()[0];
    }

    /** @return array{0: Service, 1: FakeDb, 2: FakeLog, 3: FakeMail, 4: FakeLimit, 5: Pimple\Container} */
    private function pair(bool $withMail = false, bool $withLimit = false): array
    {
        $db = new FakeDb();
        $log = new FakeLog();
        $mail = new FakeMail();
        $limit = new FakeLimit();
        $di = new Pimple\Container();
        $di['db'] = $db;
        $di['logger'] = $log;
        $di['crypt'] = new IdentityCrypt();
        $di['mod_config'] = static fn (string $name): array => ['issuer' => 'Test'];
        if ($withMail) {
            $system = new FakeSystem();
            $di['mod_service'] = static function (string $name) use ($mail, $system): object {
                if ($name === 'email') {
                    return $mail;
                }
                if ($name === 'system') {
                    return $system;
                }
                throw new \RuntimeException($name);
            };
        }
        if ($withLimit) {
            $di['rate_limiter'] = $limit;
        }
        $service = new Service();
        $service->setDi($di);

        return [$service, $db, $log, $mail, $limit, $di];
    }
}

final class FakeDb
{
    public array $execs = [];
    public mixed $row = null;

    public int $affected = 1;

    /** @var list<int> */
    public array $affectedQueue = [];

    public function exec(string $sql, array $params = []): int
    {
        $this->execs[] = [$sql, $params];
        if ($this->affectedQueue !== []) {
            return array_shift($this->affectedQueue);
        }

        return $this->affected;
    }

    public array $names = [];

    public function getRow(string $sql, array $params = []): mixed
    {
        if (str_starts_with($sql, 'SELECT name FROM admin')) {
            $id = (int) ($params['id'] ?? 0);

            return isset($this->names[$id]) ? ['name' => $this->names[$id]] : null;
        }

        return $this->row;
    }
}

final class FakeLog
{
    public array $lines = [];

    public function warning(string $message): void
    {
        $this->lines[] = $message;
    }

    public function info(string $message): void
    {
        $this->lines[] = $message;
    }
}

final class FakeMail
{
    public array $sent = [];

    public bool $throw = false;

    public function sendMail(mixed ...$args): bool
    {
        if ($this->throw) {
            throw new \RuntimeException('smtp down');
        }
        $this->sent[] = $args;

        return true;
    }
}

final class FakeRequest
{
    public object $request;

    public function __construct(private string $code, private string $ip = '203.0.113.9', private string $locale = '')
    {
        $code = $this->code;
        $locale = $this->locale;
        $this->request = new class($code, $locale) {
            public function __construct(private string $code, private string $locale)
            {
            }

            public function get(string $key): string
            {
                if ($key === 'tajhost2fa_locale') {
                    return $this->locale;
                }

                return $this->code;
            }
        };
    }

    public function getContent(): string
    {
        return '';
    }

    public function getClientIp(): string
    {
        return $this->ip;
    }
}

final class FakeLimit
{
    public array $calls = [];

    public function consumeOrThrow(string $policy, string $subject): void
    {
        $this->calls[] = [$policy, $subject];
    }
}

final class FakeSystem
{
    public function getParamValue(string $key): ?string
    {
        return $key === 'company_email' ? 'billing@example.com' : null;
    }
}

final class IdentityCrypt
{
    public function decrypt(mixed $value): mixed
    {
        return $value;
    }
}
