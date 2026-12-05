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
                "/__pluralTrans\(\s*'((?:\\\\'|[^'])*)'\s*,\s*'((?:\\\\'|[^'])*)'/",
                "/'((?:\\\\'|[^'])*)'\s*\|trans/",
                "/InformationException\(\s*'((?:\\\\'|[^'])*)'/",
            ] as $pattern) {
                if (preg_match_all($pattern, $text, $matches)) {
                    foreach ($matches[1] as $id) {
                        $ids[stripcslashes($id)] = true;
                    }
                    if (isset($matches[2])) {
                        foreach ($matches[2] as $id) {
                            if ($id !== '') {
                                $ids[stripcslashes($id)] = true;
                            }
                        }
                    }
                }
            }
        }

        $po = (string) file_get_contents($root . '/docs/locale/ar_SA.po');
        $this->assertStringContainsString('Plural-Forms: nplurals=6;', $po);
        $entries = [];
        if (preg_match_all('/^msgid "(.*)"\nmsgstr "(.*)"$/m', $po, $found, PREG_SET_ORDER)) {
            foreach ($found as $row) {
                if ($row[1] !== '') {
                    $entries[stripcslashes($row[1])] = stripcslashes($row[2]);
                }
            }
        }
        if (preg_match('/msgid "(.*)"\nmsgid_plural "(.*)"\n((?:msgstr\[\d+\] ".*"\n)+)/', $po, $plural)) {
            $forms = [];
            if (preg_match_all('/msgstr\[(\d+)\] "(.*)"/', $plural[3], $formRows, PREG_SET_ORDER)) {
                foreach ($formRows as $row) {
                    $forms[(int) $row[1]] = stripcslashes($row[2]);
                }
            }
            $this->assertCount(6, $forms);
            foreach ($forms as $form) {
                $this->assertNotSame('', $form);
            }
            $entries[stripcslashes($plural[1])] = $forms[1];
            $entries[stripcslashes($plural[2])] = $forms[3];
        }

        $missing = array_diff(array_keys($ids), array_keys($entries));
        $this->assertSame([], array_values($missing), 'Arabic catalogue is missing: ' . implode(' | ', $missing));
        foreach ($ids as $id => $unused) {
            $this->assertNotSame('', $entries[$id], $id);
            unset($unused);
        }
        $this->assertStringContainsString(':min دقائق', $entries['Too many wrong codes. Try again in :min minutes.']);
    }
}
