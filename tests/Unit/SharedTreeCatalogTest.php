<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SharedTreeCatalog;
use Tests\TestCase;

class SharedTreeCatalogTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/mw-catalog-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/Templates/Simple/resources/assets', 0777, true);
        mkdir($this->root.'/Templates/Simple.real-20261218', 0777, true);
        mkdir($this->root.'/public/templates/simple', 0777, true);
        mkdir($this->root.'/Modules/Accordion', 0777, true);

        file_put_contents($this->root.'/Templates/Simple/composer.json', json_encode([
            'name' => 'microweber-templates/simple',
            'version' => '3.1.0',
        ]));
        file_put_contents($this->root.'/public/templates/simple/screenshot.jpg', 'jpeg');
        file_put_contents($this->root.'/Templates/Simple.real-20261218/composer.json', '{"version":"9.9.9"}');
        file_put_contents($this->root.'/Modules/Accordion/module.json', json_encode([
            'name' => 'Accordion',
            'alias' => 'accordion',
            'description' => 'Folding panels',
        ]));
        file_put_contents($this->root.'/Modules/Accordion/composer.json', json_encode([
            'name' => 'modules/accordion',
            'version' => '1.4.2',
        ]));

        config([
            'virtualmin.shared_mw_path' => $this->root,
            'virtualmin.modules_path' => '',
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_templates_skip_backup_dirs_and_mark_published_thumbnails(): void
    {
        $catalog = new SharedTreeCatalog;
        $rows = $catalog->templates();

        $this->assertCount(1, $rows);
        $this->assertSame('Simple', $rows[0]['name']);
        $this->assertSame('3.1.0', $rows[0]['version']);
        $this->assertTrue($rows[0]['published']);
        $this->assertTrue($rows[0]['has_thumbnail']);
        $this->assertSame(
            realpath($this->root.'/public/templates/simple/screenshot.jpg'),
            $catalog->templateThumbnailFile('Simple'),
        );
        $this->assertNull($catalog->templateThumbnailFile('../etc/passwd'));
    }

    public function test_modules_read_module_json_from_the_shared_modules_dir(): void
    {
        $rows = (new SharedTreeCatalog)->modules();

        $this->assertCount(1, $rows);
        $this->assertSame('Accordion', $rows[0]['name']);
        $this->assertSame('accordion', $rows[0]['alias']);
        $this->assertSame('1.4.2', $rows[0]['version']);
        $this->assertSame('Folding panels', $rows[0]['description']);
        $this->assertSame($this->root.'/Modules', (new SharedTreeCatalog)->modulesRoot());
    }

    public function test_modules_path_override_is_honored(): void
    {
        $other = $this->root.'/elsewhere';
        mkdir($other.'/Faq', 0777, true);
        file_put_contents($other.'/Faq/module.json', '{"name":"Faq","alias":"faq"}');
        config(['virtualmin.modules_path' => $other]);

        $rows = (new SharedTreeCatalog)->modules();

        $this->assertSame(['Faq'], array_column($rows, 'name'));
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path.'/'.$item;
            if (is_dir($full)) {
                $this->removeTree($full);
            } else {
                unlink($full);
            }
        }
        rmdir($path);
    }
}
