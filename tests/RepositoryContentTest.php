<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The repository is public and generic: it names no institution, host, person or private address, and no planning ids.
 * Addresses are the ones it needs (its own and its dependencies' repositories, GitHub's API, a standard's) or the reserved
 * examples only: example.org, example.test, the documentation addresses and the trial's private one.
 */
final class RepositoryContentTest extends TestCase
{
    private const FORBIDDEN = [
        'an address other than a dependency\'s, a standard\'s or a reserved example' =>
            '~https?://(?!github\.com/digiszter/(?:adapter-unifi|module-api|module-testkit)\b|api\.github\.com\b|www\.apache\.org\b|www\.w3\.org\b|docs\.renovatebot\.com\b|[a-z0-9.-]*\bexample\.(?:org|test)\b|192\.0\.2\.\d+\b|\$|<)[a-z0-9.-]+~i',
        'a planning id' => '/\b(?:D|T)-\d{2,3}\b|\b[A-Z]{3}-\d{4}\b|#\d{3,}/',
        'a real domain' => '/@(?![a-z0-9.-]*\bexample\.(?:org|test)\b)[a-z0-9.-]+\.[a-z]{2,}/i',
        'a private address other than the trial\'s' => '/\b(?:192\.168|172\.(?:1[6-9]|2\d|3[01]))\.\d+\.\d+|\b10\.(?!200\.0\.1\b)\d+\.\d+\.\d+/',
    ];

    public function testItNamesNoInstitutionHostOrPlanningId(): void
    {
        $root = dirname(__DIR__);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => !in_array($file->getFilename(), ['vendor', '.git', '.phpunit.cache', 'composer.lock'], true),
        ));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getPathname() === __FILE__) {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            foreach (self::FORBIDDEN as $what => $pattern) {
                if (preg_match($pattern, $text, $match) === 1) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1).': '.$what.' ('.$match[0].')';
                }
            }
        }
        $this->assertSame([], $found);
    }
}
