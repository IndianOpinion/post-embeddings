<?php

declare(strict_types=1);

namespace IndianOpinion\PostEmbeddings\Tests\Unit;

use Composer\Autoload\ClassLoader;
use IndianOpinion\PostEmbeddings\Admin\Screen;
use IndianOpinion\PostEmbeddings\Sidecar\Sidecar;
use IndianOpinion\PostEmbeddings\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * The plugin runs without packed-vectors loaded, as happens when it is
 * installed with Composer and the site does not load the library. Nothing
 * may fatal, and the admin must be told why the sidecar is missing.
 */
final class MissingLibraryTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNothingFatalsAndTheAdminIsTold(): void
    {
        $this->hideLibrary();
        $p = $this->post();
        $q = $this->post();
        $this->okRow($p->ID, self::axis(8, 0));
        $this->okRow($q->ID, self::axis(8, 0, 0.5));

        self::assertFalse(Sidecar::libraryLoaded());
        $notice = $this->plugin->screen->noticeHtml();
        self::assertStringContainsString('packed-vectors library is not loaded', $notice);

        // The status screen renders.
        $html = $this->plugin->screen->renderPage();
        self::assertStringContainsString('Not built', $html);

        // The Rebuild button reports a failure instead of a fatal error.
        $result = $this->plugin->screen->handle(['op' => 'rebuild', '_wpnonce' => 'valid-' . Screen::ACTION . '_rebuild']);
        self::assertSame('rebuild_failed', $result);
        self::assertSame('library_missing', $this->plugin->state->get('sidecar_error'));
        self::assertStringContainsString('reason=library_missing', implode("\n", $this->logLines));
        self::assertStringContainsString('library_missing', $this->plugin->screen->renderPage());

        // Site Health names the cause instead of a missing file.
        $health = $this->plugin->health->testSidecarAge();
        self::assertSame('critical', $health['status']);
        self::assertStringContainsString('packed-vectors library is not loaded', $health['label']);

        // The scheduled rebuild returns without building.
        self::assertNull($this->plugin->sidecar->rebuild($this->key(), 8));
        self::assertNull($this->plugin->sidecar->info($this->key()));
    }

    public function testNoNoticeWhenTheLibraryIsLoaded(): void
    {
        self::assertTrue(Sidecar::libraryLoaded());
        self::assertStringNotContainsString('packed-vectors', $this->plugin->screen->noticeHtml());
    }

    /** Make the Composer autoloader forget packed-vectors for this process. */
    private function hideLibrary(): void
    {
        foreach (spl_autoload_functions() as $loader) {
            if (is_array($loader) && $loader[0] instanceof ClassLoader) {
                $loader[0]->setPsr4('IndianOpinion\\PackedVectors\\', []);
            }
        }
        self::assertFalse(class_exists(\IndianOpinion\PackedVectors\Builder::class));
    }
}
