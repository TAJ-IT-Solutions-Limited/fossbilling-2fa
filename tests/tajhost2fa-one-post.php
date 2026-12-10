<?php

declare(strict_types=1);

if (!class_exists(\Pimple\Container::class)) {
    eval('namespace Pimple; class Container extends \\ArrayObject {}');
}
if (!interface_exists(\FOSSBilling\InjectionAwareInterface::class)) {
    eval(<<<'PHP'
namespace FOSSBilling;
interface InjectionAwareInterface { public function setDi(\Pimple\Container $di): void; public function getDi(): ?\Pimple\Container; }
namespace FOSSBilling\Interfaces;
interface WidgetProviderInterface { public function getWidgets(): array; }
PHP);
}

$root = dirname(__DIR__);
require_once $root . '/src/Totp.php';
require_once $root . '/src/Service.php';

use Box\Mod\Tajhost2fa\Service;
use Box\Mod\Tajhost2fa\Totp;

if (!class_exists(\FOSSBilling\InformationException::class)) {
    eval(<<<'PHP'
namespace FOSSBilling;
class InformationException extends \Exception
{
    public function __construct(string $message = '', $null = null, protected ?int $errorCode = null)
    {
        parent::__construct($message, (int) ($errorCode ?? 0));
    }
}
PHP);
}

function assertTrue(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

/** @param class-string $class */
function assertThrows(string $class, callable $fn, string $message): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        assertTrue($e instanceof $class, $message . ' (got ' . $e::class . ')');

        return;
    }
    throw new RuntimeException('FAIL: ' . $message . ' (no exception)');
}

class Tajhost2faMockDb
{
    public int $enabledAdminCount = 0;
    public int $enabledClientCount = 0;
    /** @var list<array<string, mixed>> */
    public array $execLog = [];

    public function getRow(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'COUNT(*)') && str_contains($sql, 'user_type')) {
            $type = $params['t'] ?? '';

            return ['c' => $type === Service::TYPE_ADMIN ? $this->enabledAdminCount : $this->enabledClientCount];
        }

        return [];
    }

    public function exec(string $sql, array $params = []): int
    {
        $this->execLog[] = ['sql' => $sql, 'params' => $params];

        return 1;
    }
}

final class Tajhost2faMockRequest
{
    public object $request;

    public function __construct(mixed $code = null)
    {
        $this->request = new class ($code) {
            public function __construct(private mixed $code) {}

            public function get(string $key): mixed
            {
                return $key === Service::FIELD ? $this->code : null;
            }
        };
    }

    public function getContent(): string
    {
        return '';
    }

    public function getClientIp(): string
    {
        return '0.0.0.0';
    }
}

final class Tajhost2faMockRateLimiter
{
    /** @var list<array{0: string, 1: string|null}> */
    public array $resetCalls = [];

    public function resetIp(string $ip, ?string $policy = null): int
    {
        $this->resetCalls[] = [$ip, $policy];

        return 1;
    }
}

final class Tajhost2faMockCrypt
{
    public function encrypt(string $plain): string
    {
        return 'enc:' . $plain;
    }

    public function decrypt(string $cipher): string
    {
        return str_starts_with($cipher, 'enc:') ? substr($cipher, 4) : '';
    }
}

/** @return array<string, mixed> */
function makeDi(Tajhost2faMockDb $db, Tajhost2faMockRequest $request, Tajhost2faMockRateLimiter $limiter, array $modConfig = []): array
{
    $system = new class {
        public function getParamValue(string $key): string
        {
            return $key === 'company_name' ? 'TestCo' : '';
        }
    };

    return [
        'db' => $db,
        'request' => $request,
        'rate_limiter' => $limiter,
        'crypt' => new Tajhost2faMockCrypt(),
        'mod_config' => static fn (string $mod) => $mod === 'tajhost2fa' ? $modConfig : [],
        'mod_service' => static fn (string $mod) => $mod === 'system' ? $system : null,
        'logger' => new class {
            public function info(): void {}
        },
    ];
}

function makeService(array $di): Service
{
    $service = new Service();
    $container = new \Pimple\Container();
    foreach ($di as $key => $value) {
        $container[$key] = $value;
    }
    $service->setDi($container);

    return $service;
}

$db = new Tajhost2faMockDb();
$db->enabledAdminCount = 0;
$svc = makeService(makeDi($db, new Tajhost2faMockRequest(), new Tajhost2faMockRateLimiter(), ['enforce_admin' => '1']));
assertTrue($svc->loginFormShowsCodeField(Service::TYPE_ADMIN), 'enforce_admin shows field');

$db->enabledAdminCount = 2;
$svc = makeService(makeDi($db, new Tajhost2faMockRequest(), new Tajhost2faMockRateLimiter(), ['enforce_admin' => '0']));
assertTrue($svc->loginFormShowsCodeField(Service::TYPE_ADMIN), 'any enrolled admin shows field');

$db->enabledAdminCount = 0;
$svc = makeService(makeDi($db, new Tajhost2faMockRequest(), new Tajhost2faMockRateLimiter(), ['enforce_admin' => '0']));
assertTrue(!$svc->loginFormShowsCodeField(Service::TYPE_ADMIN), 'no admin 2FA hides field');

$db->enabledClientCount = 1;
$svc = makeService(makeDi($db, new Tajhost2faMockRequest(), new Tajhost2faMockRateLimiter(), ['allow_clients' => '1']));
assertTrue($svc->loginFormShowsCodeField(Service::TYPE_CLIENT), 'client 2FA on shows field');

$svc = makeService(makeDi($db, new Tajhost2faMockRequest(), new Tajhost2faMockRateLimiter(), ['allow_clients' => '0']));
assertTrue(!$svc->loginFormShowsCodeField(Service::TYPE_CLIENT), 'client 2FA off hides field');

$limiter = new Tajhost2faMockRateLimiter();
$svc = makeService(makeDi(new Tajhost2faMockDb(), new Tajhost2faMockRequest(), $limiter));
$svc->verifyLogin(Service::TYPE_ADMIN, 1);
assertTrue($limiter->resetCalls === [['0.0.0.0', 'api_login']], 'no-2FA login resets api_login');

$secret = Totp::generateSecret();
$record = [
    'id' => 9,
    'user_type' => Service::TYPE_ADMIN,
    'user_id' => 5,
    'enabled' => 1,
    'secret' => 'enc:' . $secret,
    'pending_secret' => null,
    'backup_codes' => '[]',
    'last_step' => 0,
    'failed_attempts' => 0,
    'locked_until' => null,
];
$db = new class ($record) extends Tajhost2faMockDb {
    public function __construct(private array $record) {}

    public function getRow(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'COUNT(*)')) {
            return ['c' => 1];
        }
        if (str_contains($sql, 'user_id') && isset($params['u'])) {
            return $this->record;
        }

        return parent::getRow($sql, $params);
    }
};
$limiter = new Tajhost2faMockRateLimiter();
$svc = makeService(makeDi($db, new Tajhost2faMockRequest(''), $limiter, ['enforce_admin' => '1']));
assertThrows(
    \FOSSBilling\InformationException::class,
    static fn () => $svc->verifyLogin(Service::TYPE_ADMIN, 5),
    'missing code throws 2001 path',
);
assertTrue($limiter->resetCalls === [], '2001 does not reset api_login');

$dbWrong = new class ($record) extends Tajhost2faMockDb {
    public function __construct(private array $record) {}

    public function getRow(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'COUNT(*)')) {
            return ['c' => 1];
        }
        if (str_contains($sql, 'user_id') && isset($params['u'])) {
            return $this->record;
        }

        return parent::getRow($sql, $params);
    }
};
$svc = makeService(makeDi($dbWrong, new Tajhost2faMockRequest('000000'), new Tajhost2faMockRateLimiter(), ['enforce_admin' => '1']));
assertThrows(
    \FOSSBilling\InformationException::class,
    static fn () => $svc->verifyLogin(Service::TYPE_ADMIN, 5),
    'wrong code rejected',
);
$failedUpdate = false;
foreach ($dbWrong->execLog as $entry) {
    if (str_contains($entry['sql'], 'failed_attempts') && (int) ($entry['params']['f'] ?? 0) === 1) {
        $failedUpdate = true;
    }
}
assertTrue($failedUpdate, 'wrong code increments failed_attempts');

$step = Totp::currentStep();
$code = Totp::codeAt($secret, $step);
$liveRecord = $record;
$dbOk = new class ($liveRecord) extends Tajhost2faMockDb {
    public function __construct(private array $record) {}

    public function getRow(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'COUNT(*)')) {
            return ['c' => 1];
        }
        if (str_contains($sql, 'user_id') && isset($params['u'])) {
            return $this->record;
        }

        return parent::getRow($sql, $params);
    }
};
$limiter = new Tajhost2faMockRateLimiter();
$svc = makeService(makeDi($dbOk, new Tajhost2faMockRequest($code), $limiter, ['enforce_admin' => '1']));
$svc->verifyLogin(Service::TYPE_ADMIN, 5);
assertTrue($limiter->resetCalls === [['0.0.0.0', 'api_login']], 'valid code login resets api_login');

echo "OK tajhost2fa-one-post\n";