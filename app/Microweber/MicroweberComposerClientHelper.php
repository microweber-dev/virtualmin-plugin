<?php

declare(strict_types=1);

namespace App\Microweber;

use MicroweberPackages\ComposerClient\Client as ComposerClient;
use MicroweberPackages\SharedServerScripts\MicroweberDownloader;

/**
 * Bridge between `App\Jobs\DownloadMicroweber` and the upstream
 * `microweber-packages/composer-client` + `shared-server-scripts`
 * packages.
 *
 * The job probes for two candidate FQNs and logs a warning if
 * neither exists, so a project-local helper can stand in without
 * editing the job. Without this class the job's runDownloader()
 * stages all early-return and the shared MW tree at
 * /usr/share/microweber/latest stays empty — every domain create
 * then fails with "Shared tree is missing artisan".
 *
 * Both instances are memoised so the three downloader stages
 * (core / modules / templates) all share the same authenticated
 * ComposerClient and don't repeat the prepareHeaders() handshake.
 */
class MicroweberComposerClientHelper
{
    protected ?ComposerClient $composerClient = null;

    protected ?MicroweberDownloader $downloader = null;

    public function getComposerClientInstance(): ComposerClient
    {
        if ($this->composerClient === null) {
            $this->composerClient = new ComposerClient;
        }

        return $this->composerClient;
    }

    public function getMicroweberDownloaderInstance(): MicroweberDownloader
    {
        if ($this->downloader === null) {
            $this->downloader = new MicroweberDownloader;
            $this->downloader->setComposerClient($this->getComposerClientInstance());
        }

        return $this->downloader;
    }
}
