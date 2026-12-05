<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CatalogueTest extends TestCase
{
    public function testEveryTransStringHasAnArabicEntry(): void
    {
        $root = dirname(__DIR__);
        $ids = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
        foreach ($iterator as $file) {
            if (!$file->isFile() || !preg_match('/\.(php|twig)$/', $file->getFilename())) {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            foreach ([
                "/__trans\(\s*'((?:\\\\'|[^'])*)'/",
                "/'((?:\\\\'|[^'])*)'\s*\|trans/",
                "/InformationException\(\s*'((?:\\\\'|[^'])*)'/",
            ] as $pattern) {
                if (preg_match_all($pattern, $text, $matches)) {
                    foreach ($matches[1] as $id) {
                        $ids[stripcslashes($id)] = true;
                    }
                }
            }
        }

        $po = (string) file_get_contents($root . '/docs/locale/ar_SA.po');
        $entries = [];
        if (preg_match_all('/^msgid "(.*)"\nmsgstr "(.*)"$/m', $po, $found, PREG_SET_ORDER)) {
            foreach ($found as $row) {
                if ($row[1] !== '') {
                    $entries[stripcslashes($row[1])] = stripcslashes($row[2]);
                }
            }
        }

        $missing = array_diff(array_keys($ids), array_keys($entries));
        $this->assertSame([], array_values($missing), 'Arabic catalogue is missing: ' . implode(' | ', $missing));
        foreach ($ids as $id => $unused) {
            $this->assertNotSame('', $entries[$id], $id);
            unset($unused);
        }
        $this->assertSame('رموز خاطئة كثيرة. أعد المحاولة بعد :min دقيقة.', $entries['Too many wrong codes. Try again in :min minutes.']);
    }
}
