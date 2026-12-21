<?php

declare(strict_types=1);

namespace App\Tests\Job;

use App\Job\SiteRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Covers App\Job\SiteRenderer.
 *
 * Uses the real ssg-library rather than a mock. It only reads and writes directories, so
 * running it is cheap and checks the actual build and its result.
 */
final class SiteRendererTest extends TestCase
{
    private string $tmp;
    private string $contentDir;
    private string $outputDir;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/worker-render-test-' . bin2hex(random_bytes(6));
        $this->contentDir = $this->tmp . '/content_unarchived';
        $this->outputDir = $this->tmp . '/output';

        mkdir($this->contentDir . '/Cats', 0o755, true);
        mkdir($this->outputDir, 0o755, true);

        file_put_contents($this->contentDir . '/Readme.md', "# Welcome\n\nSome **bold** text.\n");
        file_put_contents($this->contentDir . '/Cats/Readme.md', "# Cats\n\nThey nap.\n");
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmp)) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
    }

    public function testRendersPagesIntoTheOutputDirectory(): void
    {
        $pages = (new SiteRenderer())->render($this->contentDir, $this->outputDir, 'my_collective');

        self::assertGreaterThan(0, $pages);
        self::assertFileExists($this->outputDir . '/index.html');
        self::assertFileExists($this->outputDir . '/Cats/index.html');

        $html = (string) file_get_contents($this->outputDir . '/index.html');
        self::assertStringContainsString('Welcome', $html);
        self::assertStringContainsString('<strong>bold</strong>', $html);
    }

    /** The heading comes from BuildJob::$title. Without this the header would read the library's default on every published site. */
    public function testPutsTheGivenSiteTitleOnThePage(): void
    {
        (new SiteRenderer())->render($this->contentDir, $this->outputDir, 'my_collective');

        self::assertStringContainsString(
            'my_collective',
            (string) file_get_contents($this->outputDir . '/index.html'),
        );
    }

    /** The library copies these out of its own src/. A vendored install missing them renders an unstyled site rather than failing. */
    public function testCopiesTheStylesheetAndThemeScript(): void
    {
        (new SiteRenderer())->render($this->contentDir, $this->outputDir, 'my_collective');

        self::assertFileExists($this->outputDir . '/style.css');
        self::assertFileExists($this->outputDir . '/theme.js');
    }

    /**
     * InvalidArgumentException, not RuntimeException, and the retry budget turns on the difference.
     * An archive with no pages renders the same nothing however often it is fetched, so the client is told at once.
     */
    public function testAnArchiveWithNoPagesIsATerminalContentError(): void
    {
        $empty = $this->tmp . '/empty';
        mkdir($empty, 0o755, true);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('no .md file found');

        (new SiteRenderer())->render($empty, $this->outputDir, 'my_collective');
    }

    /** Collectives exports put pages in subdirectories, so only a tree with no .md at all is a content error. */
    public function testAPageInASubdirectoryIsEnoughToRender(): void
    {
        $nested = $this->tmp . '/nested';
        mkdir($nested . '/Cats', 0o755, true);
        file_put_contents($nested . '/Cats/index.md', "# Cats\n");

        self::assertGreaterThan(0, (new SiteRenderer())->render($nested, $this->outputDir, 'my_collective'));
    }

    public function testForwardsTheLayoutRenderOptionToSiteBuilder(): void
    {
        (new SiteRenderer())->render($this->contentDir, $this->outputDir, 'my_collective', ['layout' => 'topnav']);

        self::assertStringContainsString(
            '`topnav` layout',
            (string) file_get_contents($this->outputDir . '/layout.css'),
        );
    }

    /** The worker passes render_options on unchecked; ssg-library rejects anything but a JSON object. */
    public function testRenderOptionsThatAreNotAnObjectAreRejectedBySiteBuilder(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('render_options must be a JSON object, got a list');

        (new SiteRenderer())->render($this->contentDir, $this->outputDir, 'my_collective', ['a', 'b']);
    }

    /** ssg-library ignores an option it does not know, so a misspelled key cannot stop a publish. */
    public function testUnknownRenderOptionsAreIgnoredBySiteBuilder(): void
    {
        self::assertGreaterThan(
            0,
            (new SiteRenderer())->render($this->contentDir, $this->outputDir, 'my_collective', ['unsupported' => 'whatever']),
        );
    }
}
