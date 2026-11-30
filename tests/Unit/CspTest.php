<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

/**
 * The Content-Security-Policy forbids inline scripts and styles
 * (script-src 'self'; style-src 'self'), so browsers silently ignore them.
 * This fails if a view slips one in.
 */
final class CspTest extends TestCase
{
    public function testViewsHaveNoInlineStylesScriptsOrHandlers(): void
    {
        $root = dirname(__DIR__, 2) . '/app/Views';
        $problems = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            $rel = substr($file->getPathname(), strlen($root) + 1);
            if (preg_match('/\sstyle\s*=\s*["\']/i', $src)) {
                $problems[] = "{$rel}: inline style attribute";
            }
            if (preg_match('/<style[\s>]/i', $src)) {
                $problems[] = "{$rel}: <style> block";
            }
            if (preg_match_all('/<script\b([^>]*)>/i', $src, $m)) {
                foreach ($m[1] as $attrs) {
                    if (!str_contains($attrs, 'src=') && !str_contains($attrs, 'application/json')) {
                        $problems[] = "{$rel}: inline <script>";
                    }
                }
            }
            if (preg_match('/\son(click|change|submit|load|input|keyup|keydown)\s*=/i', $src)) {
                $problems[] = "{$rel}: inline event handler";
            }
        }
        $this->assertSame([], $problems);
    }

    public function testJsToggledPanelsStartWithTheHiddenAttribute(): void
    {
        $root = dirname(__DIR__, 2) . '/app/Views';
        $layout = (string) file_get_contents($root . '/layouts/app.php');
        $modal = (string) file_get_contents($root . '/partials/confirm_modal.php');
        $this->assertNotContains('class="dropdown-menu hidden"', $layout);
        $this->assertNotContains('class="app-sidebar-backdrop hidden"', $layout);
        $this->assertNotContains('class="app-modal hidden"', $modal);
        $this->assertContains('data-dropdown-menu hidden>', $layout);
        $this->assertContains('data-sidebar-close hidden>', $layout);
        $this->assertContains('aria-hidden="true" hidden>', $modal);
    }
}
