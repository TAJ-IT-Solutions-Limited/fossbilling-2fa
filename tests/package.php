<?php

declare(strict_types=1);

$repo = dirname(__DIR__);
$tar = sys_get_temp_dir() . '/pkg-' . bin2hex(random_bytes(4)) . '.tar';
exec('git -c core.autocrlf=false -C ' . escapeshellarg($repo) . ' -c tar.umask=022 archive --format=tar -o ' . escapeshellarg($tar) . ' HEAD', $out, $code);
if ($code !== 0 || !is_file($tar)) {
    fwrite(STDERR, "git archive failed\n");
    exit(1);
}
$listed = [];
exec('tar -tf ' . escapeshellarg($tar), $listed, $listCode);
unlink($tar);
if ($listCode !== 0) {
    fwrite(STDERR, "tar list failed\n");
    exit(1);
}
$forbidden = ['.github/', '.gitignore', '.gitattributes', 'tests/', 'phpunit.xml', 'phpunit.xml.dist', 'composer.json', 'composer.lock', 'bin/', 'docs/', 'dist/'];
$failed = 0;
foreach ($listed as $path) {
    $path = str_replace('\\', '/', $path);
    foreach ($forbidden as $prefix) {
        if ($path === $prefix || str_starts_with($path, $prefix)) {
            fwrite(STDERR, "FAIL package contains $path\n");
            $failed++;
            break;
        }
    }
}
if ($listed === []) {
    fwrite(STDERR, "FAIL package is empty\n");
    $failed++;
}
if ($failed > 0) {
    fwrite(STDERR, "$failed failed\n");
    exit(1);
}
echo "package paths passed\n";
