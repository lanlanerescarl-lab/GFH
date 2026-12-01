<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\View\AppView;
use Gfh\Core\View\AssetUrls;
use Gfh\Core\View\PosServiceWorker;
use Gfh\Core\View\SuperAdminAssetUrls;
use Gfh\Core\View\SuperAdminView;
use Gfh\Core\View\TemplateLocator;
use Gfh\Tests\Support\TemplateTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch FONT-1: verifies that all four page layouts preload the above-the-fold latin WOFF2 fonts
 * before the first stylesheet link, with valid attributes, base-path support, no external hosts,
 * existing font binaries under public/assets/fonts/, and full POS service-worker precache alignment.
 */
final class FontPreloadTest extends TestCase
{
    /** @var list<string> */
    private const PRELOADED_FONTS = [
        'inter-regular.woff2',
        'inter-semibold.woff2',
        'source-serif-4-semibold.woff2',
        'source-serif-4-bold.woff2',
    ];

    private TemplateTree $tree;
    private string $project;

    protected function setUp(): void
    {
        $this->project = dirname(__DIR__, 2);
        $this->tree = new TemplateTree();

        foreach (TemplateLocator::APPS as $app) {
            foreach (['layout', 'partials/nav'] as $file) {
                $this->tree->put(
                    'templates/' . $app . '/' . $file . '.php',
                    (string) file_get_contents($this->project . '/templates/' . $app . '/' . $file . '.php'),
                );
            }
            if ($app === 'shop') {
                foreach (glob($this->project . '/templates/shop/partials/*.php') ?: [] as $partial) {
                    $this->tree->put(
                        'templates/shop/partials/' . basename($partial),
                        (string) file_get_contents($partial),
                    );
                }
            }
            $this->tree->put(
                'templates/' . $app . '/home.php',
                '<?php $this->layout("layout"); $this->start("title"); echo $this->e("Home"); $this->end(); ?><h1>Welcome</h1>',
            );
        }

        foreach (['layout', 'partials/nav'] as $file) {
            $this->tree->put(
                'templates/superadmin/' . $file . '.php',
                (string) file_get_contents($this->project . '/templates/superadmin/' . $file . '.php'),
            );
        }
        $this->tree->put(
            'templates/superadmin/page.php',
            '<?php $this->layout("layout", ["bare" => $bare ?? false]); $this->start("title"); echo $this->e("Overview"); $this->end(); ?><h1>Overview</h1>',
        );
    }

    protected function tearDown(): void
    {
        $this->tree->remove();
    }

    private function renderLayout(string $layout, string $basePath): string
    {
        if ($layout === 'superadmin' || $layout === 'superadmin-bare') {
            $view = new SuperAdminView($this->tree->root . '/templates/superadmin', [
                'homeUrl' => $basePath . '/superadmin',
                'assets' => new SuperAdminAssetUrls($basePath),
            ]);

            return $view->render('page', ['bare' => $layout === 'superadmin-bare']);
        }

        $view = new AppView(new TemplateLocator($this->tree->root), 'demo', $layout, [
            'organizationName' => 'Demo Store',
            'homeUrl' => $basePath . '/demo/' . $layout,
            'assets' => new AssetUrls($this->tree->root . '/public', $basePath, 'demo', $layout),
        ]);

        return $view->render('home');
    }

    /**
     * Extracts <head> and all <link ...> tags inside it with their byte offsets.
     *
     * @return array{head: string, links: list<array{tag: string, offset: int}>}
     */
    private function extractHeadLinks(string $html, string $context): array
    {
        $this->assertSame(1, preg_match('#<head\b[^>]*>(.*?)</head>#is', $html, $headMatch), $context . ': <head> must exist');
        $head = $headMatch[1];

        preg_match_all('#<link\b[^>]*>#i', $head, $linkMatches, PREG_OFFSET_CAPTURE);
        $links = [];
        foreach ($linkMatches[0] as [$tag, $offset]) {
            $links[] = ['tag' => $tag, 'offset' => $offset];
        }

        return ['head' => $head, 'links' => $links];
    }

    /** @return array<string, array{string, string}> */
    public static function layoutCases(): array
    {
        return [
            'admin (root)' => ['admin', ''],
            'admin (base path)' => ['admin', '/gfh'],
            'shop (root)' => ['shop', ''],
            'shop (base path)' => ['shop', '/gfh'],
            'pos (root)' => ['pos', ''],
            'pos (base path)' => ['pos', '/gfh'],
            'superadmin (root)' => ['superadmin', ''],
            'superadmin (base path)' => ['superadmin', '/gfh'],
            'superadmin bare (root)' => ['superadmin-bare', ''],
            'superadmin bare (base path)' => ['superadmin-bare', '/gfh'],
        ];
    }

    #[DataProvider('layoutCases')]
    public function testEveryLayoutPreloadsExactlyTheChosenFontsBeforeTheFirstStylesheet(string $layout, string $basePath): void
    {
        $context = $layout . ' [' . ($basePath === '' ? 'root' : $basePath) . ']';
        $html = $this->renderLayout($layout, $basePath);
        ['links' => $links] = $this->extractHeadLinks($html, $context);

        $firstStylesheetOffset = null;
        $preloads = [];
        foreach ($links as $entry) {
            $tag = $entry['tag'];
            if (preg_match('/\brel="stylesheet"/i', $tag) === 1 && $firstStylesheetOffset === null) {
                $firstStylesheetOffset = $entry['offset'];
            }
            if (preg_match('/\brel="preload"/i', $tag) === 1) {
                $preloads[] = $entry;
            }
        }

        $this->assertNotNull($firstStylesheetOffset, $context . ': layout must load stylesheets');
        $this->assertLessThanOrEqual(4, count($preloads), $context . ': no layout may preload more than four fonts');
        $this->assertCount(count(self::PRELOADED_FONTS), $preloads, $context . ': expected exact count of font preloads');

        $expectedPrefix = $basePath . '/assets/fonts/';
        $expectedHrefs = array_map(
            static fn (string $file): string => $expectedPrefix . $file,
            self::PRELOADED_FONTS,
        );

        $actualHrefs = [];
        foreach ($preloads as $entry) {
            $tag = $entry['tag'];
            $this->assertLessThan(
                $firstStylesheetOffset,
                $entry['offset'],
                $context . ': preload must appear before the first stylesheet link: ' . $tag,
            );
            $this->assertMatchesRegularExpression('/\bas="font"/i', $tag, $context . ': preload must set as="font": ' . $tag);
            $this->assertMatchesRegularExpression('/\btype="font\/woff2"/i', $tag, $context . ': preload must set type="font/woff2": ' . $tag);
            $this->assertMatchesRegularExpression('/\bcrossorigin(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?(?=[\s>])/i', $tag, $context . ': preload must include crossorigin: ' . $tag);

            $this->assertSame(1, preg_match('/\bhref="([^"]+)"/i', $tag, $hrefMatch), $context . ': preload must have an href: ' . $tag);
            $href = $hrefMatch[1];
            $actualHrefs[] = $href;

            // Same-origin relative path only: never an external host or protocol-relative URL.
            $this->assertStringStartsWith('/', $href, $context . ': href must be a root-relative path: ' . $href);
            $this->assertStringStartsNotWith('//', $href, $context . ': href must not be protocol-relative: ' . $href);
            $this->assertStringNotContainsString('://', $href, $context . ': href must not name a scheme or host: ' . $href);
            $parts = parse_url($href);
            $this->assertIsArray($parts, $context . ': href must parse as a URL: ' . $href);
            $this->assertArrayNotHasKey('scheme', $parts, $context . ': href must have no scheme: ' . $href);
            $this->assertArrayNotHasKey('host', $parts, $context . ': href must have no host: ' . $href);

            // Resolve back to public/assets/fonts/ even when served under a base path.
            $this->assertStringStartsWith($expectedPrefix, $href, $context . ': href must resolve under ' . $expectedPrefix);
            $filename = substr($href, strlen($expectedPrefix));
            $diskPath = $this->project . '/public/assets/fonts/' . $filename;
            $this->assertFileExists($diskPath, $context . ': preloaded font file must exist at ' . $diskPath);
            $this->assertStringStartsWith('wOF2', (string) file_get_contents($diskPath), $context . ': preloaded font must be a valid WOFF2 file: ' . $filename);
        }

        $this->assertSame($expectedHrefs, $actualHrefs, $context . ': preloaded font list must match the chosen above-the-fold fonts');
    }

    /** @return array<string, array{string}> */
    public static function basePaths(): array
    {
        return [
            'root' => [''],
            'install base path' => ['/gfh'],
        ];
    }

    #[DataProvider('basePaths')]
    public function testPosPreloadedFontsArePrecachedByPosServiceWorker(string $basePath): void
    {
        $html = $this->renderLayout('pos', $basePath);
        ['links' => $links] = $this->extractHeadLinks($html, 'pos');

        $precache = (new PosServiceWorker($this->project, $basePath, 'demo'))->precacheUrls();
        $found = 0;

        foreach ($links as $entry) {
            if (preg_match('/\brel="preload"/i', $entry['tag']) !== 1) {
                continue;
            }
            $this->assertSame(1, preg_match('/\bhref="([^"]+)"/i', $entry['tag'], $hrefMatch));
            $this->assertContains(
                $hrefMatch[1],
                $precache,
                'POS service worker must precache every preloaded font: ' . $hrefMatch[1],
            );
            $found++;
        }

        $this->assertSame(count(self::PRELOADED_FONTS), $found);
    }

    public function testChosenPreloadsAreLatinSubsetAndDeclaredInFontsCss(): void
    {
        $fontsCss = (string) file_get_contents($this->project . '/public/assets/css/fonts.css');
        $this->assertNotSame('', $fontsCss);

        foreach (self::PRELOADED_FONTS as $file) {
            $this->assertStringNotContainsString('-ext-', $file, 'Only latin subset files should be preloaded: ' . $file);
            $this->assertStringContainsString('url("../fonts/' . $file . '")', $fontsCss, 'Preloaded font must be declared in fonts.css: ' . $file);
        }
    }
}
