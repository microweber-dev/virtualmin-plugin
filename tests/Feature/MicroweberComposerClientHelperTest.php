<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Microweber\MicroweberComposerClientHelper;
use MicroweberPackages\ComposerClient\Client as ComposerClient;
use MicroweberPackages\SharedServerScripts\MicroweberDownloader;
use Tests\TestCase;

/**
 * Pins the bridge that lets `DownloadMicroweber` actually download.
 *
 * The job probes for `\App\Microweber\MicroweberComposerClientHelper`
 * by name and bails to a Log::warning if it isn't there — which is
 * silent and would result in /usr/share/microweber/latest staying
 * empty (every domain create then fails with "Shared tree is missing
 * artisan"). If a future refactor renames or moves this class, this
 * test fails loudly.
 */
class MicroweberComposerClientHelperTest extends TestCase
{
    public function test_helper_class_exists_at_the_fqn_the_job_probes_for(): void
    {
        $this->assertTrue(
            class_exists(\App\Microweber\MicroweberComposerClientHelper::class),
            'DownloadMicroweber::getComposerClientHelper() looks up this exact FQN; renaming it silently disables the shared MW tree download.'
        );
    }

    public function test_helper_returns_a_real_composer_client(): void
    {
        $helper = new MicroweberComposerClientHelper();

        $this->assertInstanceOf(ComposerClient::class, $helper->getComposerClientInstance());
    }

    public function test_helper_memoises_the_composer_client(): void
    {
        $helper = new MicroweberComposerClientHelper();
        $a = $helper->getComposerClientInstance();
        $b = $helper->getComposerClientInstance();

        $this->assertSame($a, $b);
    }

    public function test_helper_returns_a_downloader_with_the_client_wired_in(): void
    {
        $helper = new MicroweberComposerClientHelper();
        $downloader = $helper->getMicroweberDownloaderInstance();

        $this->assertInstanceOf(MicroweberDownloader::class, $downloader);
        // Calling it twice returns the same instance (memoised), so the
        // three downloader stages share state.
        $this->assertSame($downloader, $helper->getMicroweberDownloaderInstance());
    }
}
